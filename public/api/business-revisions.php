<?php
declare(strict_types=1);

// The same business lock is acquired by owners and moderators. A pending revision
// is immutable and cannot replace the public row until a moderator accepts its token.
const EV_BUSINESS_FIELDS = ['category_id','name','description','phone','whatsapp','instagram','address','latitude','longitude'];

function ev_business_locked(PDO $db, int $id, ?int $owner=null): array {
  $query=$db->prepare('SELECT * FROM businesses WHERE id=?'.($owner===null?'':' AND owner_user_id=?').' FOR UPDATE');
  $query->execute($owner===null?[$id]:[$id,$owner]);
  $row=$query->fetch(PDO::FETCH_ASSOC);
  if (!$row) throw new DomainException('business_changed');
  return $row;
}

function ev_business_revision_locked(PDO $db, int $id): ?array {
  $query=$db->prepare('SELECT * FROM business_revisions WHERE business_id=? FOR UPDATE');
  $query->execute([$id]);
  return $query->fetch(PDO::FETCH_ASSOC) ?: null;
}

function ev_business_edit(PDO $db, int $owner, int $id, array $changes, bool $approvedOnly=false): void {
  $db->beginTransaction();
  try {
    $business=ev_business_locked($db,$id,$owner);
    if ($business['status']==='approved') {
      $revision=ev_business_revision_locked($db,$id);
      if (($revision['status']??null)==='pending') throw new DomainException('business_changed');
      // An old app can submit only Instagram. All other fields remain unchanged.
      $values=array_replace($business,$changes);
      $query=$db->prepare('INSERT INTO business_revisions (business_id,'.implode(',',EV_BUSINESS_FIELDS).",status,review_token,note)
        VALUES (?,?,?,?,?,?,?,?,?,?,'pending',?,NULL)
        ON DUPLICATE KEY UPDATE ".implode(',',array_map(static fn($field)=>"$field=VALUES($field)",EV_BUSINESS_FIELDS)).",status='pending',review_token=VALUES(review_token),note=NULL");
      $query->execute([$id,...array_map(static fn($key)=>$values[$key],EV_BUSINESS_FIELDS),bin2hex(random_bytes(16))]);
    } elseif (!$approvedOnly && in_array($business['status'],['rejected','draft'],true)) {
      $values=array_replace($business,$changes);
      $query=$db->prepare('UPDATE businesses SET '.implode(',',array_map(static fn($field)=>"$field=?",EV_BUSINESS_FIELDS)).",status='pending' WHERE id=? AND owner_user_id=?");
      $query->execute([...array_map(static fn($key)=>$values[$key],EV_BUSINESS_FIELDS),$id,$owner]);
      $db->prepare('DELETE FROM business_review_notes WHERE business_id=?')->execute([$id]);
    } else {
      throw new DomainException('business_changed');
    }
    $db->commit();
  } catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    throw $e;
  }
}

function ev_business_snapshot_token(array $row): string {
  // Protect the moderation card from approvals after a rejected application is resubmitted.
  $values=array_map(static fn($field)=>$row[$field]===null?null:(string)$row[$field],EV_BUSINESS_FIELDS);
  return substr(hash('sha256',json_encode($values,JSON_THROW_ON_ERROR)),0,32);
}

function ev_business_review(PDO $db, int $id, string $kind, ?string $token, string $decision, string $note): void {
  $db->beginTransaction();
  try {
    $business=ev_business_locked($db,$id);
    if ($kind==='revision') {
      $revision=ev_business_revision_locked($db,$id);
      if ($business['status']!=='approved'||!$revision||$revision['status']!=='pending'
          ||$token===null||!hash_equals($revision['review_token'],$token)) throw new DomainException('business_changed');
      if ($decision==='approved') {
        if (!ev_business_has_point($revision)) throw new DomainException('business_changed');
        $query=$db->prepare('UPDATE businesses SET '.implode(',',array_map(static fn($field)=>"$field=?",EV_BUSINESS_FIELDS))." WHERE id=? AND status='approved'");
        $query->execute([...array_map(static fn($key)=>$revision[$key],EV_BUSINESS_FIELDS),$id]);
        $db->prepare('DELETE FROM business_revisions WHERE business_id=?')->execute([$id]);
      } else {
        $db->prepare("UPDATE business_revisions SET status='rejected',note=? WHERE business_id=?")->execute([$note,$id]);
      }
    } else {
      if ($business['status']!=='pending'||$token===null||!hash_equals(ev_business_snapshot_token($business),$token)||($decision==='approved'&&!ev_business_has_point($business))) throw new DomainException('business_changed');
      $db->prepare("UPDATE businesses SET status=? WHERE id=? AND status='pending'")->execute([$decision,$id]);
      if ($decision==='rejected') {
        $db->prepare('INSERT INTO business_review_notes(business_id,note) VALUES (?,?) ON DUPLICATE KEY UPDATE note=VALUES(note)')->execute([$id,$note]);
      } else {
        $db->prepare('DELETE FROM business_review_notes WHERE business_id=?')->execute([$id]);
      }
    }
    $db->commit();
  } catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    throw $e;
  }
}

function ev_business_has_point(array $row): bool {
  return $row['latitude']!==null && $row['longitude']!==null && trim((string)$row['address'])!==''
    && abs((float)$row['latitude'])<=90 && abs((float)$row['longitude'])<=180;
}

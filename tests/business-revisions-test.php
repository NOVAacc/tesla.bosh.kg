<?php
declare(strict_types=1);
require_once __DIR__.'/../public/api/business-revisions.php';
function checkBusiness(bool $condition,string $message): void {
  if (!$condition) throw new RuntimeException($message);
}
function conflictBusiness(callable $fn): void {
  try { $fn(); } catch (DomainException $e) { return; }
  throw new RuntimeException('Expected a conflict');
}
$record=['category_id'=>1,'name'=>'EV Service','description'=>'Diagnostics','phone'=>'+996555123456',
  'whatsapp'=>null,'instagram'=>'https://www.instagram.com/evservice/','address'=>'Bishkek',
  'latitude'=>'42.8700000','longitude'=>'74.5900000'];
checkBusiness(ev_business_has_point($record),'Valid coordinates');
checkBusiness(!ev_business_has_point(array_replace($record,['latitude'=>null])),'No point');
checkBusiness(ev_business_snapshot_token($record)!==ev_business_snapshot_token(array_replace($record,['name'=>'New'])),'Token covers changed fields');
$dsn=getenv('BUSINESS_TEST_DSN');
if (!$dsn) { echo "Business revision pure checks OK (database not configured)\n"; exit; }
if (!str_contains($dsn,'dbname=business_test;')) throw new RuntimeException('Use an isolated business_test database');
$db=new PDO($dsn,'root',(string)getenv('BUSINESS_TEST_DB_PASSWORD'),[
  PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
foreach (['001_accounts.sql','012_business_review_notes.sql','051_business_instagram.sql','052_business_revisions.sql'] as $migration) {
  $sql=preg_replace('/^\s*--.*$/m','',file_get_contents(__DIR__.'/../database/'.$migration));
  foreach (explode(';',$sql) as $statement) if (trim($statement)!=='') $db->exec($statement);
}
$db->exec("INSERT INTO users(email,password_hash) VALUES ('owner@example.test','test'),('other@example.test','test')");
$owner=(int)$db->query("SELECT id FROM users WHERE email='owner@example.test'")->fetchColumn();
$other=(int)$db->query("SELECT id FROM users WHERE email='other@example.test'")->fetchColumn();
$category=(int)$db->query("SELECT id FROM business_categories WHERE slug='ev-service'")->fetchColumn();
$shop=(int)$db->query("SELECT id FROM business_categories WHERE slug='dealership'")->fetchColumn();
$record['category_id']=$category;
$insert=$db->prepare("INSERT INTO businesses(owner_user_id,".implode(',',EV_BUSINESS_FIELDS).",status) VALUES (?,?,?,?,?,?,?,?,?,?,?)");
function createBusiness(PDO $db,PDOStatement $insert,int $owner,array $record,string $status): int {
  $insert->execute([$owner,...array_map(static fn($field)=>$record[$field],EV_BUSINESS_FIELDS),$status]);
  return (int)$db->lastInsertId();
}
$id=createBusiness($db,$insert,$owner,$record,'approved');
$second=createBusiness($db,$insert,$owner,array_replace($record,['name'=>'Second company']),'pending');
$public=static fn(int $id)=>$db->query("SELECT * FROM businesses WHERE id=$id AND status='approved'")->fetch();
$revision=static fn(int $id)=>$db->query("SELECT * FROM business_revisions WHERE business_id=$id")->fetch();
$original=$public($id);
checkBusiness(!$public($second),'First-time pending company is not public');
conflictBusiness(fn()=>ev_business_edit($db,$other,$id,['name'=>'Stolen']));
ev_business_edit($db,$owner,$id,['name'=>'EV Shop','category_id'=>$shop,'phone'=>null,'whatsapp'=>'+996555234567','instagram'=>null,'latitude'=>42.9]);
$draft=$revision($id);
checkBusiness($public($id)===$original,'Submitting changes does not affect public data');
checkBusiness($draft['name']==='EV Shop'&&$draft['status']==='pending'&&$draft['phone']===null&&$draft['instagram']===null,'Revision stores all proposed fields');
conflictBusiness(fn()=>ev_business_edit($db,$owner,$id,['name'=>'Another edit']));
conflictBusiness(fn()=>ev_business_review($db,$id,'revision','wrong','approved',''));
ev_business_review($db,$id,'revision',$draft['review_token'],'rejected','Confirm address');
checkBusiness($public($id)===$original&&$revision($id)['note']==='Confirm address','Rejected update preserves public data and reviewer note');
ev_business_edit($db,$owner,$id,['name'=>'EV Shop corrected','category_id'=>$shop,'instagram'=>null,'latitude'=>42.9]);
$new=$revision($id);
conflictBusiness(fn()=>ev_business_review($db,$id,'revision',$draft['review_token'],'approved',''));
ev_business_review($db,$id,'revision',$new['review_token'],'approved','');
checkBusiness($public($id)['name']==='EV Shop corrected'&&(int)$public($id)['category_id']===$shop&&$public($id)['instagram']===null&&!$revision($id),'Approval atomically publishes revision and clears it');
ev_business_edit($db,$owner,$id,['instagram'=>'https://www.instagram.com/newprofile/'],true);
checkBusiness($public($id)['instagram']===null&&$revision($id)['instagram']==='https://www.instagram.com/newprofile/','Legacy Instagram edit is also moderated');
$pending=$db->query("SELECT * FROM businesses WHERE id=$second")->fetch();
$token=ev_business_snapshot_token($pending);
ev_business_review($db,$second,'new',$token,'rejected','Fix name');
ev_business_edit($db,$owner,$second,['name'=>'Second fixed']);
conflictBusiness(fn()=>ev_business_review($db,$second,'new',$token,'approved',''));
$pending=$db->query("SELECT * FROM businesses WHERE id=$second")->fetch();
ev_business_review($db,$second,'new',ev_business_snapshot_token($pending),'approved','');
checkBusiness($public($second)['name']==='Second fixed','Second company follows its independent review lifecycle');
$db->exec("DELETE FROM businesses WHERE id=$id");
checkBusiness(!$revision($id),'Deleting a company cascades private revisions');
echo "Business revision database checks passed\n";

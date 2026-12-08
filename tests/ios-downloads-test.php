<?php
declare(strict_types=1);
require __DIR__.'/../tools/sync-ios-downloads.php';

$header = "Territory\tDevice\tDate\tDownload Type\tCounts\tApp Apple Identifier\n";
$lines = [
  ['KG','iPhone','2026-12-04','First-time Download',4,ASC_APP_ID],
  ['KG','iPad','2026-12-04','first-time download',3,ASC_APP_ID],
  ['KG','iPhone','2026-12-04','Redownload',2,ASC_APP_ID],
  ['KG','iPhone','2026-12-04','Auto-update',9,ASC_APP_ID],
  ['KG','Mac','2026-12-04','First-time Download',9,ASC_APP_ID],
  ['US','iPhone','2026-12-05','First-time Download',8,ASC_APP_ID],
  ['US','iPhone','2026-12-04','Redownload',9,'1111'],
];
$segments = [
  $header.implode("\n", array_map(static fn($r)=>implode("\t",$r),array_slice($lines,0,2))),
  $header.implode("\n", array_map(static fn($r)=>implode("\t",$r),array_slice($lines,2))),
];
$days = [];
foreach ($segments as $segment) asc_download_rows($segment, '2026-12-04', $days);
if ($days !== ['2026-12-04'=>['KG'=>[7,2]]]) throw new RuntimeException('Incorrect App Store download totals.');
try {
  asc_download_rows("Date\tCounts\n", '2026-12-04', $days);
  throw new LogicException('Invalid report should be rejected.');
} catch (RuntimeException $e) {
  if (!str_contains($e->getMessage(), 'Missing Apple report column')) throw $e;
}
echo "App Store download report fixtures passed.\n";

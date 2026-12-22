<?php
declare(strict_types=1);
require_once __DIR__.'/../public/api/business-profile.php';
foreach (['@EV.Shop','ev.shop','https://www.instagram.com/ev.shop/?igsh=example','instagram.com/ev.shop'] as $input) {
  if (ev_business_instagram($input)!=='https://www.instagram.com/ev.shop/') throw new RuntimeException('Profile normalization failed');
}
if (ev_business_instagram('')!==null) throw new RuntimeException('Empty Instagram must be optional');
foreach (['https://evil.example/ev.shop','javascript:alert(1)','https://instagram.com.evil.example/ev','https://instagram.com/p/post/','https://www.instagram.com/@shop','@a..b','@a.','reels',[]] as $input) {
  try { ev_business_instagram($input); } catch (InvalidArgumentException $e) { continue; }
  throw new RuntimeException('Invalid profile accepted');
}
echo "Business Instagram validation OK\n";

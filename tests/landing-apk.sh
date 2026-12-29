#!/usr/bin/env bash
set -euo pipefail
node --check public/root-landing.js
php -l public/api/landing-apk.php
php -l public/api/apk-verifier.php
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
cp public/api/{landing-apk,apk-verifier}.php "$work/"
cd "$work"
export EV_PRIVATE_ENV="$work/.env"
sdk=$(find "$ANDROID_HOME/build-tools" -name apksigner | sort -V | tail -1)
android=$(find "$ANDROID_HOME/platforms" -name android.jar | sort -V | tail -1)
keytool -genkeypair -keystore test.p12 -alias test -keyalg RSA -keysize 2048 -storepass changeit -dname CN=Test
pin=$(keytool -exportcert -keystore test.p12 -alias test -storepass changeit | sha256sum | cut -d' ' -f1)
cat >root-access.php <<'PHP'
<?php
function ev_session(){ session_start(); }
function ev_user(){ return []; }
function ev_root_access($u){ return true; }
function ev_csrf($body){}
PHP
cat >router.php <<'PHP'
<?php
$_SERVER['REQUEST_METHOD']='POST';
$_POST=['action'=>$argv[1],'id'=>$argv[2],'current'=>$argv[3]??'','last'=>'1','offset'=>0];
if ($argv[1]==='chunk') $_FILES['part']=['error'=>0,'size'=>filesize('test.apk'),'tmp_name'=>'test.apk'];
require 'landing-apk.php';
PHP
upload(){ php router.php chunk 11111111111111111111111111111111; }
current=''
for i in 1 2 3 4; do
  cat >AndroidManifest.xml <<XML
<manifest xmlns:android="http://schemas.android.com/apk/res/android" package="kg.bosh.tesla" android:versionName="1.$i" android:versionCode="$i"><uses-sdk android:minSdkVersion="24"/><application/></manifest>
XML
  "$(dirname "$sdk")/aapt" package -f -M AndroidManifest.xml -I "$android" -F unsigned.apk
  "$sdk" sign --ks test.p12 --ks-pass pass:changeit --v1-signing-enabled false --v2-signing-enabled true --v3-signing-enabled false --v4-signing-enabled false --out test.apk unsigned.apk
  if [ "$i" = 1 ]; then
    upload | jq -e '.error != null'
    sed -i "s/8eb84b51ae0c2043b5adae13ef5aed728a8c9c7241cb31bbcbf9049f63a687e0/$pin/" apk-verifier.php
    cp test.apk original
    printf X | dd of=test.apk bs=1 seek=0 conv=notrunc
    upload | jq -e '.error != null'
    mv original test.apk
  fi
  result=$(upload)
  echo "$result"
  jq -e ".draft.code == $i" <<<"$result"
  id=$(jq -r .draft.id <<<"$result")
  php router.php publish "$id" "$current" | jq -e --arg id "$id" '.active==$id'
  previous=$current
  current=$id
done
test "$(find .landing-apk -name '*.apk' | wc -l)" -eq 3
php router.php rollback "$previous" "$current" | jq -e --arg id "$previous" '.active==$id'
php -r '$_SERVER["REQUEST_METHOD"]="GET"; $_GET["download"]=1; require "landing-apk.php";' | cmp - ".landing-apk/$previous.apk"
jq -e --arg id "$previous" '.history[$id].downloads==1' .landing-apk/state.json

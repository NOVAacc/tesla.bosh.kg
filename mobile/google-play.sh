#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
version=${1:?Pass versionName, e.g. 1.0.0}
code=${2:?Pass unique versionCode}
[[ $version =~ ^[0-9]{1,6}\.[0-9]{1,6}\.[0-9]{1,6}$ && $code =~ ^[1-9][0-9]{0,9}$ && $code -le 2100000000 ]] || exit 2
channel=${3:-play}
case "$channel" in
  play) ;;
  site-apk)
    [[ $code -gt 2 ]] || exit 2
    : "${BOSH_SITE_KEYSTORE:?Set original site keystore}" "${BOSH_SITE_ALIAS:?Set original site alias}"
    [[ "$BOSH_SITE_KEYSTORE" = /* && -f "$BOSH_SITE_KEYSTORE" ]]
    for tool in apksigner zipalign apkanalyzer; do command -v "$tool" >/dev/null; done
    ;;
  *) exit 2 ;;
esac
export BOSH_CODE="$code" BOSH_APP_VERSION="$version"
config=${BOSH_FIREBASE:-$HOME/.bosh/google-services.json}
[[ "$config" = /* && -s "$config" ]] || { echo "Missing Firebase Android config: $config"; exit 1; }
node -e 'if(!require(process.argv[1]).client.some(c=>c.client_info.android_client_info?.package_name==="kg.bosh.tesla")) throw Error("Wrong Firebase package")' "$config"
out="$HOME/BoshCharge-$version-$code"
[[ "$channel" != site-apk ]] || out="$out-site"
mkdir "$out"
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
git rev-parse HEAD > "$out/commit.txt"
git archive HEAD mobile public | tar -xf - -C "$work"
cd "$work/mobile"
[[ ! -e android ]] || { echo "Review tracked Android project first"; exit 1; }
npm ci
npm test
npm run build
npm run android:add
cp "$config" android/app/google-services.json
npm run android:sync
node --input-type=module <<'JS'
import fs from 'node:fs';
const file='android/app/build.gradle';
let src=fs.readFileSync(file,'utf8');
for(const [key,value] of Object.entries({versionName:JSON.stringify(process.env.BOSH_APP_VERSION),versionCode:process.env.BOSH_CODE})){
 const re=new RegExp('^([ \\t]*)'+key+'\\s*(?:=\\s*)?(?:"[^"]*"|[0-9]+)\\s*$','m');
 if(!re.test(src)||!value) throw Error(key);
 src=src.replace(re,'$1'+key+' '+value);
}
fs.writeFileSync(file,src);
if(!/targetSdkVersion\s*=\s*(?:3[6-9]|[4-9]\d)\b/.test(fs.readFileSync('android/variables.gradle','utf8'))) throw Error('Check target SDK >=36');
const manifest='android/app/src/main/AndroidManifest.xml';
let xml=fs.readFileSync(manifest,'utf8');
if(!xml.includes('@mipmap/bosh_icon')) {
for(const name of ['icon','roundIcon']){
 const re=new RegExp('android:'+name+'="[^"]+"');
 if(!re.test(xml)) throw Error(name);
 xml=xml.replace(re,'android:'+name+'="@drawable/bosh_launcher"');
}
fs.writeFileSync(manifest,xml);
fs.mkdirSync('android/app/src/main/res/drawable-nodpi',{recursive:true});
fs.copyFileSync('../public/icons/icon-512.png','android/app/src/main/res/drawable-nodpi/bosh_launcher.png');
}
JS
if [[ "$channel" == site-apk ]]; then
  node site-apk/register.mjs
  cd android
  bash gradlew --no-daemon :app:assembleRelease :app:lintRelease
  zipalign -P 16 -f 4 app/build/outputs/apk/release/app-release-unsigned.apk aligned.apk
  apksigner sign --ks "$BOSH_SITE_KEYSTORE" --ks-key-alias "$BOSH_SITE_ALIAS" --out signed.apk aligned.apk
  apksigner verify --print-certs signed.apk > "$out/certificate.txt"
  grep -Fx 'Signer #1 certificate SHA-256 digest: 8eb84b51ae0c2043b5adae13ef5aed728a8c9c7241cb31bbcbf9049f63a687e0' "$out/certificate.txt"
  [[ $(apkanalyzer manifest application-id signed.apk) == kg.bosh.tesla ]]
  [[ $(apkanalyzer manifest version-code signed.apk) == "$code" ]]
  [[ $(apkanalyzer manifest version-name signed.apk) == "$version" ]]
  cp signed.apk "$out/BoshCharge-$code.apk"
  cd "$out"
  shasum -a 256 *.apk > SHA256SUMS
  echo "$out"
  exit 0
fi
cd android
bash gradlew --no-daemon :app:assembleDebug :app:bundleRelease :app:lintRelease
cp app/build/outputs/apk/debug/app-debug.apk "$out/"
cp app/build/outputs/bundle/release/app-release.aab "$out/unsigned.aab"
cp ../../public/icons/icon-512.png "$out/"
cd "$out"
if [[ -n "${BOSH_KEYSTORE:-}" ]]; then
  jarsigner -keystore "$BOSH_KEYSTORE" -signedjar upload.aab unsigned.aab "${BOSH_ALIAS:?Set upload alias}"
  jarsigner -verify upload.aab
fi
shasum -a 256 *.apk *.aab > SHA256SUMS
echo "$out"

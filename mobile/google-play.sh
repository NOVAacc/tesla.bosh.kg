#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
version=${1:?Pass versionName, e.g. 1.0.0}
code=${2:?Pass unique versionCode}
[[ $version =~ ^[0-9]{1,6}\.[0-9]{1,6}\.[0-9]{1,6}$ && $code =~ ^[1-9][0-9]{0,9}$ && $code -le 2100000000 ]] || exit 2
export BOSH_CODE="$code" BOSH_APP_VERSION="$version"
config=${BOSH_FIREBASE:-$HOME/.bosh/google-services.json}
[[ "$config" = /* && -s "$config" ]] || { echo "Missing Firebase Android config: $config"; exit 1; }
node -e 'if(!require(process.argv[1]).client.some(c=>c.client_info.android_client_info?.package_name==="kg.bosh.tesla")) throw Error("Wrong Firebase package")' "$config"
out="$HOME/BoshCharge-$version-$code"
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

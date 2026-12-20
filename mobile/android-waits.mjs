import {copyFile, mkdir, readFile, writeFile} from 'node:fs/promises';

function layout(dense) {
  const cell = i => `<LinearLayout android:id="@+id/wait_cell${i}" android:visibility="gone"
    android:layout_width="match_parent" android:layout_height="wrap_content" android:gravity="center_vertical">
    <TextView android:id="@+id/wait_label${i}" android:layout_width="0dp" android:layout_weight="1"
      android:layout_height="wrap_content" android:maxLines="1" android:ellipsize="end"
      android:textSize="${dense?12:14}sp" android:includeFontPadding="false" style="@style/TextAppearance.Compat.Notification"/>
    <Chronometer android:id="@+id/wait_time${i}" android:layout_width="wrap_content"
      android:layout_height="wrap_content" android:paddingStart="4dp" android:fontFamily="monospace"
      android:includeFontPadding="false" android:textSize="${dense?12:15}sp" style="@style/TextAppearance.Compat.Notification.Title"/>
  </LinearLayout>`;
  const column = start => `<LinearLayout android:layout_width="0dp" android:layout_weight="1"
    android:layout_height="wrap_content" android:orientation="vertical" android:paddingStart="${start?8:0}dp">
    ${Array.from({length:5},(_,i)=>cell(start+i)).join('\n')}
  </LinearLayout>`;
  return `<LinearLayout xmlns:android="http://schemas.android.com/apk/res/android"
    android:layout_width="match_parent" android:layout_height="wrap_content" android:orientation="vertical">
    <TextView android:id="@+id/wait_title" android:layout_width="match_parent" android:maxLines="1"
      android:layout_height="wrap_content" android:textSize="14sp" android:includeFontPadding="false"
      style="@style/TextAppearance.Compat.Notification.Title"/>
    <LinearLayout android:layout_width="match_parent" android:layout_height="wrap_content" android:orientation="horizontal">
      ${column(0)}${dense?column(5):''}
    </LinearLayout>
  </LinearLayout>`;
}

export async function configureWaits(javaDir, manifest) {
  const res = 'android/app/src/main/res/';
  for (const folder of ['drawable','drawable-nodpi','mipmap-anydpi-v26','layout'])
    await mkdir(res+folder,{recursive:true});
  const put = (name,xml) => writeFile(res+name,xml);
  await copyFile(new URL('./android-waits/BoshConnectorActivity.java',import.meta.url),javaDir+'/BoshConnectorActivity.java');
  const activity=javaDir+'/MainActivity.java';
  const code=await readFile(activity,'utf8');
  const register='registerPlugin(BoshConnectorActivity.class);';
  const anchor='registerPlugin(BoshOperatorLauncherPlugin.class);';
  if(!code.includes(anchor)) throw Error('Missing Capacitor plugin registration');
  if(!code.includes(register)) await writeFile(activity,code.replace(anchor,anchor+'\n        '+register));
  await put('layout/bosh_wait.xml',layout(false));
  await put('layout/bosh_dense.xml',layout(true));
  await put('drawable/bosh_bolt.xml',`<vector xmlns:android="http://schemas.android.com/apk/res/android"
    android:width="24dp" android:height="24dp" android:viewportWidth="24" android:viewportHeight="24">
    <path android:fillColor="#FFFFFFFF" android:pathData="M13,1 L4,14 L11,14 L9,23 L20,9 L13,9 Z"/>
  </vector>`);
  await copyFile(new URL('./ios-assets/AppIcon.png',import.meta.url),res+'drawable-nodpi/bosh_original.png');
  await mkdir(res+'mipmap-nodpi',{recursive:true});
  await put('mipmap-nodpi/bosh_icon.xml','<bitmap xmlns:android="http://schemas.android.com/apk/res/android" android:src="@drawable/bosh_original" android:gravity="fill"/>');
  await put('mipmap-anydpi-v26/bosh_icon.xml',`<adaptive-icon xmlns:android="http://schemas.android.com/apk/res/android">
    <background android:drawable="@android:color/black"/>
    <foreground><inset android:drawable="@drawable/bosh_original" android:inset="16.67%"/></foreground>
  </adaptive-icon>`);
  let xml=(await readFile(manifest,'utf8')).replace(/android:(icon|roundIcon)="[^"]+"/g,'android:$1="@mipmap/bosh_icon"');
  if(!xml.includes('BoshConnectorActivity$Refresh'))
    xml=xml.replace('</application>',()=>'<receiver android:name=".BoshConnectorActivity$Refresh" android:exported="false"/>\n    </application>');
  await writeFile(manifest,xml);
}

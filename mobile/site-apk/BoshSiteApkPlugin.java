package kg.bosh.tesla;

import android.content.Intent;
import android.content.pm.PackageInfo;
import android.net.Uri;
import com.getcapacitor.JSObject;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;

@CapacitorPlugin(name = "BoshSiteApk")
public class BoshSiteApkPlugin extends Plugin {
    @PluginMethod
    public void installed(PluginCall call) {
        try {
            PackageInfo info = getContext().getPackageManager()
                .getPackageInfo(getContext().getPackageName(), 0);
            JSObject result = new JSObject();
            result.put("versionCode", androidx.core.content.pm.PackageInfoCompat.getLongVersionCode(info));
            result.put("version", info.versionName);
            call.resolve(result);
        } catch (Exception e) {
            call.reject("Cannot read installed version", e);
        }
    }

    @PluginMethod
    public void browse(PluginCall call) {
        String url = call.getString("url");
        if (url == null || !url.matches("https://charge\\.bosh\\.kg/BoshCharge[-A-Za-z0-9_.()]*\\.apk")) {
            call.reject("Unexpected APK address");
            return;
        }
        try {
            Intent browser = new Intent(Intent.ACTION_VIEW, Uri.parse(url));
            browser.addCategory(Intent.CATEGORY_BROWSABLE);
            getActivity().startActivity(browser);
            call.resolve();
        } catch (RuntimeException e) {
            call.reject("Browser unavailable", e);
        }
    }
}

package kg.bosh.tesla;

import android.content.Intent;
import android.content.pm.PackageManager;
import android.net.Uri;
import com.getcapacitor.JSObject;
import com.getcapacitor.Plugin;
import com.getcapacitor.PluginCall;
import com.getcapacitor.PluginMethod;
import com.getcapacitor.annotation.CapacitorPlugin;

@CapacitorPlugin(name = "BoshOperatorLauncher")
public class BoshOperatorLauncherPlugin extends Plugin {
    @PluginMethod
    public void notificationStatus(PluginCall call) {
        JSObject result = new JSObject();
        result.put("enabled", androidx.core.app.NotificationManagerCompat.from(getContext()).areNotificationsEnabled());
        call.resolve(result);
    }

    @PluginMethod
    public void notificationSettings(PluginCall call) {
        String app = getContext().getPackageName();
        try {
            Intent intent = new Intent(android.provider.Settings.ACTION_APP_NOTIFICATION_SETTINGS)
                .putExtra(android.provider.Settings.EXTRA_APP_PACKAGE, app);
            if (android.os.Build.VERSION.SDK_INT < 26 || intent.resolveActivity(getContext().getPackageManager()) == null) {
                intent = new Intent(android.provider.Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.parse("package:" + app));
            }
            getActivity().startActivity(intent);
            call.resolve();
        } catch (RuntimeException e) {
            call.reject("Settings unavailable");
        }
    }

    private static boolean allowed(String name) {
        return "kg.spark.main".equals(name) || "tech.weway.app.kg".equals(name)
            || "kg.evion.app".equals(name) || "com.aits.tazatok".equals(name)
            || "kg.redpay".equals(name);
    }

    @PluginMethod
    public void open(PluginCall call) {
        String name = call.getString("packageName");
        if (!allowed(name)) {
            call.reject("Unknown charging operator");
            return;
        }
        getActivity().runOnUiThread(() -> {
            PackageManager manager = getContext().getPackageManager();
            boolean opened = false;
            try {
                Intent launch = manager.getLaunchIntentForPackage(name);
                if (launch != null) {
                    getActivity().startActivity(launch);
                    opened = true;
                }
            } catch (RuntimeException ignored) {}
            if (!opened) {
                try {
                    Intent store = new Intent(Intent.ACTION_VIEW, Uri.parse("market://details?id=" + name));
                    store.setPackage("com.android.vending");
                    getActivity().startActivity(store);
                    opened = true;
                } catch (RuntimeException ignored) {}
            }
            if (!opened) {
                try {
                    getActivity().startActivity(new Intent(Intent.ACTION_VIEW,
                        Uri.parse("https://play.google.com/store/apps/details?id=" + name)));
                    opened = true;
                } catch (RuntimeException ignored) {}
            }
            JSObject result = new JSObject();
            result.put("opened", opened);
            call.resolve(result);
        });
    }
}

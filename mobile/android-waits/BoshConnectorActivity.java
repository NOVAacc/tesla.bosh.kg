package kg.bosh.tesla;

import android.app.*;
import android.content.*;
import android.os.*;
import android.widget.RemoteViews;
import com.getcapacitor.*;
import com.getcapacitor.annotation.CapacitorPlugin;
import com.getcapacitor.annotation.Permission;
import com.getcapacitor.annotation.PermissionCallback;
import android.util.Log;
import org.json.*;

@CapacitorPlugin(name = "BoshConnectorActivity", permissions = {
    @Permission(alias = "waitNotifications", strings = {"android.permission.POST_NOTIFICATIONS"})
})
public class BoshConnectorActivity extends Plugin {
    private static final String CHANNEL = "bosh_waits";
    private static final String TARGET = "kg.bosh.tesla.WAIT_STATION";
    private static final int ID = 73215;
    private static final int FLAGS = PendingIntent.FLAG_UPDATE_CURRENT | PendingIntent.FLAG_IMMUTABLE;
    private static final Handler clock = new Handler(Looper.getMainLooper());
    private static final Handler expiry = new Handler(Looper.getMainLooper());
    private String station;
    private boolean warned;
    private static final String TAG = "BoshWait";

    @Override public void load() {
        Log.i(TAG, "Wait plugin ready v2");
        consume(getActivity().getIntent());
    }

    private void consume(Intent intent) {
        if (intent != null && intent.hasExtra(TARGET)) {
            station = intent.getStringExtra(TARGET);
            intent.removeExtra(TARGET);
        }
    }

    @Override protected void handleOnNewIntent(Intent intent) {
        if (intent.hasExtra(TARGET)) {
            consume(intent);
            notifyListeners("openStation", new JSObject());
        }
    }

    @PluginMethod public void takeStation(PluginCall call) {
        clock.post(() -> {
            JSObject result = new JSObject();
            if (station != null) result.put("station", station);
            station = null;
            call.resolve(result);
        });
    }

    @PluginMethod public void sync(PluginCall call) {
        Context ctx = getContext().getApplicationContext();
        JSArray waits = call.getArray("waits", new JSArray());
        clock.post(() -> {
            ctx.getSharedPreferences(CHANNEL, 0).edit().putString("rows", waits.toString()).apply();
            Log.i(TAG, "sync count=" + waits.length());
            if (waits.length() == 0) warned = false;
            SharedPreferences prefs = ctx.getSharedPreferences(CHANNEL, 0);
            if (waits.length() > 0 && Build.VERSION.SDK_INT >= 33 &&
                !ctx.getSystemService(NotificationManager.class).areNotificationsEnabled() &&
                !prefs.getBoolean("asked", false) &&
                getPermissionState("waitNotifications") != PermissionState.DENIED) {
                prefs.edit().putBoolean("asked", true).apply();
                requestPermissionForAlias("waitNotifications", call, "afterPermission");
                return;
            }
            finishSync(call);
        });
    }

    @PermissionCallback private void afterPermission(PluginCall call) {
        clock.post(() -> finishSync(call));
    }

    private void finishSync(PluginCall call) {
        Context ctx = getContext().getApplicationContext();
        try {
            render(ctx);
            NotificationManager nm = ctx.getSystemService(NotificationManager.class);
            boolean blocked = !nm.areNotificationsEnabled();
            boolean muted = Build.VERSION.SDK_INT >= 26 && nm.getNotificationChannel(CHANNEL) != null &&
                nm.getNotificationChannel(CHANNEL).getImportance() == NotificationManager.IMPORTANCE_NONE;
            if (!blocked && !muted) warned = false;
            if (!warned && (blocked || muted) && ctx.getSharedPreferences(CHANNEL, 0).contains("rows")
                    && !getActivity().isFinishing() && getActivity().hasWindowFocus()) {
                warned = true;
                new AlertDialog.Builder(getActivity())
                    .setTitle("Таймер ожидания скрыт")
                    .setMessage(blocked ? "Разрешите уведомления Bosh Charge для показа таймера."
                        : "Включите канал «Ожидание разъёма» для показа таймера.")
                    .setNegativeButton("Позже", null)
                    .setPositiveButton("Настройки", (dialog, which) -> {
                        Intent settings = new Intent(android.provider.Settings.ACTION_APPLICATION_DETAILS_SETTINGS,
                            android.net.Uri.parse("package:" + ctx.getPackageName()));
                        if (Build.VERSION.SDK_INT >= 26) {
                            Intent specific = new Intent(blocked ? "android.settings.APP_NOTIFICATION_SETTINGS"
                                : "android.settings.CHANNEL_NOTIFICATION_SETTINGS")
                                .putExtra("android.provider.extra.APP_PACKAGE", ctx.getPackageName())
                                .putExtra("android.provider.extra.CHANNEL_ID", CHANNEL);
                            if (specific.resolveActivity(ctx.getPackageManager()) != null) settings = specific;
                        }
                        getActivity().startActivity(settings);
                    }).show();
            }
            call.resolve();
        } catch (RuntimeException e) {
            Log.e(TAG, "Unable to show wait", e);
            call.reject("Не удалось показать таймер", e);
        }
    }

    public static class Refresh extends BroadcastReceiver {
        @Override public void onReceive(Context context, Intent intent) {
            render(context.getApplicationContext());
        }
    }

    private static PendingIntent open(Context ctx, JSONObject row, int index) {
        Intent i = new Intent(ctx, MainActivity.class)
            .addFlags(Intent.FLAG_ACTIVITY_CLEAR_TOP | Intent.FLAG_ACTIVITY_SINGLE_TOP)
            .putExtra(TARGET, row.optString("stationId"));
        return PendingIntent.getActivity(ctx, ID + index, i, FLAGS);
    }

    private static void render(Context ctx) {
        NotificationManager nm = ctx.getSystemService(NotificationManager.class);
        AlarmManager alarms = ctx.getSystemService(AlarmManager.class);
        PendingIntent next = PendingIntent.getBroadcast(ctx, ID, new Intent(ctx, Refresh.class), FLAGS);
        expiry.removeCallbacksAndMessages(null);
        alarms.cancel(next);
        SharedPreferences prefs = ctx.getSharedPreferences(CHANNEL, 0);
        JSONArray rows = new JSONArray();
        long now = System.currentTimeMillis(), base = SystemClock.elapsedRealtime();
        try {
            JSONArray saved = new JSONArray(prefs.getString("rows", "[]"));
            for (int i=0; i<saved.length() && rows.length()<10; i++) {
                JSONObject row = saved.optJSONObject(i);
                if (row != null && row.optLong("expiresAt") * 1000L > now) rows.put(row);
            }
        } catch (JSONException ignored) {}
        int count = rows.length();
        if (count == 0) {
            nm.cancel(ID);
            prefs.edit().remove("rows").apply();
            return;
        }
        if (!nm.areNotificationsEnabled()) {
            Log.w(TAG, "Notification permission disabled");
            return;
        }
        if (Build.VERSION.SDK_INT >= 26) {
            NotificationChannel channel = new NotificationChannel(CHANNEL, "Ожидание разъёма", NotificationManager.IMPORTANCE_DEFAULT);
            channel.setSound(null, null);
            channel.setShowBadge(false);
            nm.createNotificationChannel(channel);
            int importance = nm.getNotificationChannel(CHANNEL).getImportance();
            Log.i(TAG, "channel importance=" + importance);
            if (importance == NotificationManager.IMPORTANCE_NONE) return;
        }
        JSONObject first = rows.optJSONObject(0);
        long delay = first.optLong("expiresAt") * 1000L - now;
        String title = count == 1 ? "Ждём свободный разъём" : "Ожиданий: " + count;
        Notification.Builder b = Build.VERSION.SDK_INT >= 26 ?
            new Notification.Builder(ctx, CHANNEL).setTimeoutAfter(delay) : new Notification.Builder(ctx);
        b.setSmallIcon(R.drawable.bosh_bolt).setColor(0xffabff3d)
            .setVisibility(Notification.VISIBILITY_PRIVATE)
            .setContentTitle(title).setContentText(label(first, false))
            .setContentIntent(open(ctx, first, 0))
            .setOngoing(true).setOnlyAlertOnce(true).setShowWhen(true)
            .setWhen(now + delay).setUsesChronometer(true).setChronometerCountDown(true);
        if (count > 1) {
            b.setStyle(new Notification.DecoratedCustomViewStyle())
             .setCustomBigContentView(view(ctx, rows, title, false, base-now));
        }
        try {
            nm.notify(ID, b.build());
            Log.i(TAG, "posted count=" + count);
        } catch (SecurityException error) {
            Log.w(TAG, "Notification denied", error);
            return;
        }
        // The system owns the ticking clocks. Rebuild only at a deadline.
        expiry.postDelayed(() -> render(ctx), delay + 50);
        if (count > 1 || Build.VERSION.SDK_INT < 26)
            alarms.setAndAllowWhileIdle(AlarmManager.ELAPSED_REALTIME, base + delay + 50, next);
    }

    private static String label(JSONObject row, boolean dense) {
        return row.optString("station") + (dense ? "" : " · " + row.optString("type"));
    }

    private static RemoteViews view(Context ctx, JSONArray rows, String title, boolean compact, long offset) {
        boolean dense = !compact && rows.length() > 5;
        RemoteViews v = new RemoteViews(ctx.getPackageName(), dense ? R.layout.bosh_dense : R.layout.bosh_wait);
        v.setTextViewText(R.id.wait_title, title);
        int[] cells = {R.id.wait_cell0,R.id.wait_cell1,R.id.wait_cell2,R.id.wait_cell3,R.id.wait_cell4,R.id.wait_cell5,R.id.wait_cell6,R.id.wait_cell7,R.id.wait_cell8,R.id.wait_cell9};
        int[] labels = {R.id.wait_label0,R.id.wait_label1,R.id.wait_label2,R.id.wait_label3,R.id.wait_label4,R.id.wait_label5,R.id.wait_label6,R.id.wait_label7,R.id.wait_label8,R.id.wait_label9};
        int[] times = {R.id.wait_time0,R.id.wait_time1,R.id.wait_time2,R.id.wait_time3,R.id.wait_time4,R.id.wait_time5,R.id.wait_time6,R.id.wait_time7,R.id.wait_time8,R.id.wait_time9};
        // SystemUI can reuse a layout after a cancellation.
        for (int i=0; i<(dense ? 10 : 5); i++) {
            v.setViewVisibility(cells[i], android.view.View.GONE);
            v.setChronometer(times[i], 0L, null, false);
        }
        int n = compact ? 1 : rows.length();
        for (int i=0; i<n; i++) {
            int slot = dense && i >= (n+1)/2 ? 5+i-(n+1)/2 : i;
            JSONObject row = rows.optJSONObject(i);
            v.setViewVisibility(cells[slot], android.view.View.VISIBLE);
            v.setTextViewText(labels[slot], label(row, dense));
            v.setChronometerCountDown(times[slot], true);
            v.setChronometer(times[slot], row.optLong("expiresAt")*1000L + offset, null, true);
            v.setOnClickPendingIntent(cells[slot], open(ctx, row, i));
        }
        return v;
    }
}

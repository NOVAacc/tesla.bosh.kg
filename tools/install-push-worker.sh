#!/usr/bin/env bash
set -euo pipefail
umask 077
source_dir=${1:?Missing worker source directory}
worker_dir="$HOME/.tesla-push-worker"
php=/opt/cpanel/ea-php83/root/usr/bin/php
marker='# tesla-bosh-push-worker'
install -d -m 700 "$worker_dir" "$HOME/.tesla-station-cache" "$HOME/.bosh-finik-inbox"
stage="$(mktemp -d "$worker_dir/release.XXXXXXXX")"
old_cron="$(mktemp)"
new_cron="$(mktemp)"
cron_error="$(mktemp)"
trap 'rm -f -- "$old_cron" "$new_cron" "$cron_error"' EXIT
for file in collect-station-availability sync-ios-downloads account-bootstrap notifications fcm-push push-campaigns dispatch-push connector-alerts dispatch-connector-alerts stations station-cache smart-search dispatch-smart-search finik-storage finik-inbox dispatch-finik-webhooks; do
  install -m 600 "$source_dir/$file.php" "$stage/$file.php"
  "$php" -l "$stage/$file.php" >/dev/null
done
"$php" "$stage/dispatch-finik-webhooks.php" --check
"$php" "$stage/dispatch-push.php" --check
"$php" "$stage/dispatch-connector-alerts.php" --check
"$php" "$stage/dispatch-smart-search.php" --check
"$php" "$stage/collect-station-availability.php" --check
ln -s "$stage" "$stage/current"
previous="$(readlink "$worker_dir/current" || true)"
mv -Tf "$stage/current" "$worker_dir/current"

if ! LC_ALL=C crontab -l >"$old_cron" 2>"$cron_error"; then
  if ! grep -q '^no crontab for ' "$cron_error"; then
    cat "$cron_error" >&2
    exit 1
  fi
fi
awk '!/# tesla-bosh-push-worker$/' "$old_cron" >"$new_cron"
printf '* * * * * %s %s/current/dispatch-push.php >> %s/dispatch.log 2>&1 %s\n' \
  "$php" "$worker_dir" "$worker_dir" "$marker" >>"$new_cron"
printf '* * * * * %s %s/current/dispatch-smart-search.php >> %s/dispatch.log 2>&1 %s\n' \
  "$php" "$worker_dir" "$worker_dir" "$marker" >>"$new_cron"
printf '* * * * * %s %s/current/dispatch-finik-webhooks.php >> %s/finik-webhooks.log 2>&1 %s\n' \
  "$php" "$worker_dir" "$worker_dir" "$marker" >>"$new_cron"
printf '20 3 * * * %s %s/current/sync-ios-downloads.php --scheduled >> %s/ios-analytics.log 2>&1 %s\n' \
  "$php" "$worker_dir" "$worker_dir" "$marker" >>"$new_cron"
networks=(spark charge24 weway evion tazatok)
for offset in "${!networks[@]}"; do
  printf '%s-59/5 * * * * %s %s/current/collect-station-availability.php %s >> %s/station-availability.log 2>&1 %s\n' \
    "$offset" "$php" "$worker_dir" "${networks[$offset]}" "$worker_dir" "$marker" >>"$new_cron"
done
for network in spark charge24 weway evion tazatok; do
  printf '* * * * * %s %s/current/dispatch-connector-alerts.php %s >> %s/dispatch.log 2>&1 %s\n' \
    "$php" "$worker_dir" "$network" "$worker_dir" "$marker" >>"$new_cron"
done
if ! cmp -s "$old_cron" "$new_cron"; then
  crontab "$new_cron"
fi
if [[ "$previous" == "$worker_dir"/release.* && "$previous" != "$stage" ]]; then
  rm -rf -- "$previous"
fi
echo 'Push worker cron installed and verified.'
"$php" "$worker_dir/current/dispatch-finik-webhooks.php" >> "$worker_dir/finik-webhooks.log" 2>&1 || echo 'Finik inbox will retry on schedule.'
"$php" "$worker_dir/current/dispatch-finik-webhooks.php" --report
# Best-effort immediate sample; transient operator outages will retry on cron.
pids=()
for network in "${networks[@]}"; do
  "$php" "$worker_dir/current/collect-station-availability.php" "$network" &
  pids+=("$!")
done
for pid in "${pids[@]}"; do
  wait "$pid" || echo 'Availability collector will retry on schedule.'
done

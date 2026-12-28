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
for file in collect-station-availability sync-ios-downloads account-bootstrap notifications fcm-push news-storage push-campaigns dispatch-push connector-alerts dispatch-connector-alerts stations station-cache redpay smart-search dispatch-smart-search finik-storage finik-inbox dispatch-finik-webhooks; do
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
# Remove managed jobs and any standalone Charge24 Python worker schedule.
awk '!/# tesla-bosh-push-worker$/ && !($0 !~ /^[[:space:]]*#/ && $0 ~ /charge24-worker[.]py([[:space:]]|$)/)' "$old_cron" >"$new_cron"
printf '* * * * * %s %s/current/dispatch-push.php >> %s/dispatch.log 2>&1 %s\n' \
  "$php" "$worker_dir" "$worker_dir" "$marker" >>"$new_cron"
printf '* * * * * %s %s/current/dispatch-smart-search.php >> %s/dispatch.log 2>&1 %s\n' \
  "$php" "$worker_dir" "$worker_dir" "$marker" >>"$new_cron"
printf '* * * * * %s %s/current/dispatch-finik-webhooks.php >> %s/finik-webhooks.log 2>&1 %s\n' \
  "$php" "$worker_dir" "$worker_dir" "$marker" >>"$new_cron"
printf '20 3 * * * %s %s/current/sync-ios-downloads.php --scheduled >> %s/ios-analytics.log 2>&1 %s\n' \
  "$php" "$worker_dir" "$worker_dir" "$marker" >>"$new_cron"
# Local snapshot only. History deduplicates samples by five-minute slot.
for job in collect-station-availability dispatch-connector-alerts; do
  printf '* * * * * %s %s/current/%s.php charge24 >> %s/charge24-status.log 2>&1 %s\n' \
    "$php" "$worker_dir" "$job" "$worker_dir" "$marker" >>"$new_cron"
done
offset=0
for network in spark weway evion tazatok redpay; do
  printf '%s-59/5 * * * * %s %s/current/collect-station-availability.php %s >> %s/availability.log 2>&1 %s\n' \
    "$offset" "$php" "$worker_dir" "$network" "$worker_dir" "$marker" >>"$new_cron"
  offset=$((offset + 1))
  printf '* * * * * %s %s/current/dispatch-connector-alerts.php %s >> %s/dispatch.log 2>&1 %s\n' \
    "$php" "$worker_dir" "$network" "$worker_dir" "$marker" >>"$new_cron"
  printf '* * * * * %s %s/current/stations.php --refresh-provider %s >> %s/stations.log 2>&1 %s\n' \
    "$php" "$worker_dir" "$network" "$worker_dir" "$marker" >>"$new_cron"
done
# An extra check keeps RedPay inside its 90-second status window when a minute tick
# lands before the 60-second minimum interval. The shared cache still limits API calls.
printf '* * * * * sleep 30; %s %s/current/stations.php --refresh-provider redpay >> %s/stations.log 2>&1 %s\n' \
  "$php" "$worker_dir" "$worker_dir" "$marker" >>"$new_cron"
if ! cmp -s "$old_cron" "$new_cron"; then
  crontab "$new_cron"
fi
installed_cron="$(crontab -l)"
# Stop only this hosting account's dedicated retired Python worker, if present.
if command -v pkill >/dev/null; then
  pkill -TERM -u "$(id -u)" -f '(^|[[:space:]/])charge24-worker[.]py([[:space:]]|$)' || { rc=$?; [[ "$rc" == 1 ]] || exit "$rc"; }
fi
if grep -Eq '^[[:space:]]*[^#[:space:]].*(charge24-worker[.]py|--refresh-provider[[:space:]]+charge24)([[:space:]]|$)' <<<"$installed_cron"; then
  echo 'Retired Charge24 job still scheduled.' >&2
  exit 1
fi
for job in collect-station-availability dispatch-connector-alerts; do
  grep -Fq "/current/$job.php charge24 " <<<"$installed_cron" || exit 1
done
for network in spark weway evion tazatok redpay; do
  grep -Fq "/current/collect-station-availability.php $network " <<<"$installed_cron" || exit 1
done
if [[ "$previous" == "$worker_dir"/release.* && "$previous" != "$stage" ]]; then
  rm -rf -- "$previous"
fi
echo 'Push worker cron installed and verified.'
"$php" "$worker_dir/current/dispatch-finik-webhooks.php" --drain-and-report || echo 'Finik inbox will retry on schedule.'

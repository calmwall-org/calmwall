#!/bin/sh

# loads rebuilt DNS filter lists at once and drops answers cached under the old lists

UC="/usr/local/sbin/unbound-control -c /var/unbound/unbound.conf"

# unbound may still be starting after an earlier step of the same apply
i=0
until ${UC} status >/dev/null 2>&1; do
    i=$((i + 1))
    [ ${i} -ge 15 ] && exit 1
    sleep 1
done
${UC} reload_keep_cache >/dev/null && ${UC} flush_zone . >/dev/null

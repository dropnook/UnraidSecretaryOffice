#!/bin/bash
# The pools of this server that are fuller than <percent>, one a line («cache 83»): run.sh asks it on the test VM before a
# run. Ms. Moverelli's rule «from 80 % full» counts the whole pool, as here (smartmover/custommover_run.sh
# pool_used_pct): on a pool that is that full she also moves the base's young files, and scenarios that have nothing to
# do with it get red (2026-12-08, four of them).
#   bash pool-full.sh <percent> [<folder of the pools' cfg files> <mnt>]
max=$1 cfg=${2:-/boot/config/pools} mnt=${3:-/mnt}
for f in "$cfg"/*.cfg; do
    p=${f##*/} p=${p%.cfg} used='' avail=''
    [[ -f $f ]] && mountpoint -q "$mnt/$p" || continue
    # ZFS: /mnt/<pool> is only the root dataset, df shows next to nothing there
    ds=$(zfs list -H -o name "$mnt/$p" 2>/dev/null) && [[ -n $ds ]] && read -r used avail < <(zfs list -Hp -o used,avail "${ds%%/*}" 2>/dev/null)
    [[ $used =~ ^[0-9]+$ ]] || read -r used avail < <(df -B1 --output=used,avail "$mnt/$p" 2>/dev/null | tail -1)
    [[ $used =~ ^[0-9]+$ && $avail =~ ^[0-9]+$ ]] && ((used + avail > 0)) || continue
    ((used * 100 > max * (used + avail))) && echo "$p $(((used * 100 + used + avail - 1) / (used + avail)))"
done
exit 0

#!/bin/bash
# One night of the unencrypted USB disk's step (backup/lib/files.sh) on a real XFS, without the rest of a run: tests/usb-write-tests.php
# calls it as `unshare -m --propagation private bash usb-write-night.sh`. The engine's own libraries and, taken out of
# backup.sh, the functions the step borrows there; the shares' «snapshots» are bind mounts of $T/src/<base>/<share>.
#   T        the test's folder: src/<base>/<share>, disk.img on $DEV, data/, settings.ini, pre.sh (read last: a test's own faults)
#   RUN      the run's id (YYYYMMDD-HHMM);  SHARES  «share|base[,base]|single|split|live» per word;  MODE  step | forget | meant (HOW accept|undo, UNIT the key) | seen
# In pre.sh: boom <kill|power> - the engine killed outright, with «power» the disk's filesystem shut down first (nothing more is written)
set -uo pipefail
E="${ENGINE_DIR:?}"
export PATH="$T/bin:$PATH" UB_DATA="$T/data" UB_SETTINGS="$T/data/settings.ini" UB_NO_NOTIFY=1 UB_MNT="$T/mnt" UB_STAGE="$T/stage" UB_VAR_INI="$T/var.ini" UB_DISKS_INI="$T/disks.ini"
export UB_TGT_UUID_DIR="$T/by-uuid" UB_TGT_ID_DIR="$T/by-id" UB_TGT_ROOT="$T/targets" UB_SHARES_CFG="$T/shares" UB_BOOT="$T/boot" UB_SYS_BLOCK="$T/sys" UB_DEV="$T/dev" UB_UDEV_DATA="$T/udev"
export UB_ARRAY_LOOK="${UB_ARRAY_LOOK:-1}" UB_TGT_GONE_CONFIRM="${UB_TGT_GONE_CONFIRM:-2}" UB_FILES_ROOM="${UB_FILES_ROOM:-8388608}" UB_FILES_WAIT="${UB_FILES_WAIT:-3}" UB_TGT_MIN_FREE_PCT="${UB_TGT_MIN_FREE_PCT:-2}"
source "$E/lib/common.sh" || exit 9
LOG_FILE="$T/log"; UB_MODE=backup; DRY=0; SKIPK=0
for f in umount_tree stage_ready ro_bind share_mount_points child_in_gap item_pkg target_place_missing array_stop_check array_stop_abort; do
    eval "$(awk -v f="$f" 'index($0, f "()") == 1 { on = 1 } on { print } on && (/^}/ || /^[a-z_]+\(\) .*}$/) { exit }' "$E/backup.sh")"
done
status_write() { :; }
CLEANUP_DONE=no; CLEANUP_ARMED=yes; ARRAY_STOP=no; ARRAY_STOP_PHASE=""; ST_PHASE=kopia
TS="$RUN"; STARTED_AT="$(date -d "${RUN:0:8} ${RUN:9:2}:${RUN:11:2}" +%s)"; [[ "${CLOCK:-}" == "now" ]] && STARTED_AT="$(date +%s)"
load_settings >/dev/null 2>&1; apply_settings >/dev/null 2>&1; targets_load
MOUNT_ROOT="$T/snapshots"; MIN_FREE_GB=0
declare -a PKG_APPS=() PKG_VMS=(); declare -A PKG_APP_NAME=() PKG_VM_NAME=() SHARE_MOUNTED=() ZFS_FAILED=()
PLAN_KOPIA=(); PLAN_KITEMS=(); PLAN_MOUNT=(); PLAN_FLASH="${FLASH:-off}"; PLAN_TGT_PLACE=""; SNAPS_AT="$STARTED_AT"
ID=a0000001; TGT_OK[$ID]=yes; TGT_ORDER=( "$ID" )
boom() {
    [[ "$1" != "power" ]] || /usr/sbin/xfs_io -x -c 'shutdown' "$T/targets/$ID" 2>/dev/null || xfs_io -x -c 'shutdown' "$T/targets/$ID"
    kill -9 "$ENGINE"; kill -9 "$BASHPID"
}
# cut <function> <sed pattern> <kill|power> - the engine ends there: right before what the pattern finds in that function
cut_at() { eval "$(declare -f "$1" | sed "s#$2#boom $3; &#")"; declare -f "$1" | grep -q "boom $3" || echo "NO CUT in $1"; }
export ENGINE=$$
mkdir -p "$MOUNT_ROOT"; stage_ready || exit 9
for w in ${SHARES:-}; do
    IFS='|' read -r s bases how <<<"$w"; s="${s//%/ }"; IFS=, read -r -a bb <<<"$bases"
    INV_LOCS[$s]=""
    for b in "${bb[@]}"; do
        INV_BASE_PATH[$b]="$T/src/$b"; in_list "$b" "${INV_BASES[@]}" || INV_BASES+=( "$b" )
        d="$MOUNT_ROOT/$s"; [[ "$how" != "split" ]] || d+="/$b"
        from="$T/src/$b/$s"; INV_BASE_FS[$b]="$(stat -f -c %T "$T/src/$b")"; INV_BASE_SRC[$b]="$(findmnt -rno SOURCE "$T/src/$b")"
        if [[ "${INV_BASE_FS[$b]}" == "btrfs" ]]; then INV_LOCS[$s]+="$b|btrfs|$T/src/$b|$s"$'\n'; else INV_LOCS[$s]+="$b|zfs||"$'\n'; fi
        # a base on a real btrfs: read from a real snapshot of it; on ZFS: the plan's child datasets are those that are mounted
        if [[ "${INV_BASE_FS[$b]}" == "btrfs" && "$how" != "live" ]]; then
            [[ -d "$T/src/$b/.snap/$RUN" ]] || { mkdir -p "$T/src/$b/.snap"; btrfs subvolume snapshot -r "$T/src/$b" "$T/src/$b/.snap/$RUN" >/dev/null || exit 9; }
            from="$T/src/$b/.snap/$RUN/$s"
        elif [[ "${INV_BASE_FS[$b]}" == "zfs" ]]; then
            INV_CHILDREN[$s]+="$(zfs list -H -o mounted,name,mountpoint -r "${INV_BASE_SRC[$b]}" | awk -F'\t' -v p="$from/" -v b="$b" '$1 == "yes" && index($3, p) == 1 { print b "|" $2 "|" $3 }')"$'\n'
        fi
        mkdir -p "$d" && mount --bind "$from" "$d" && { [[ "$how" == "live" ]] || mount -o remount,ro,bind "$d"; } || exit 9
    done
    while IFS='|' read -r b _ m; do
        [[ -z "$m" ]] || { [[ "$how" == "split" ]] && d="$MOUNT_ROOT/$s/$b" || d="$MOUNT_ROOT/$s"; mount --bind "$m" "$d/${m#"$T/src/$b/$s"/}" || exit 9; }
    done <<<"${INV_CHILDREN[$s]:-}"
    SHARE_MOUNTED[$s]="$how"; PLAN_MOUNT+=( "$s" ); INV_SHARES+=( "$s" ); INV_METHOD[$s]="snap"; [[ "$how" != "live" ]] || INV_METHOD[$s]="live"
    if [[ "$(share_mode "$s")" == "kopia" ]]; then PLAN_KOPIA+=( "$s" ); elif [[ "$s" == "${DUMPS_SHARE:-}" ]]; then PLAN_TGT_PLACE="$s"; fi
done
[[ "$PLAN_FLASH" != "snapshot" ]] || { mkdir -p "$MOUNT_ROOT/$FLASH_SOURCE_NAME" && mount --bind "$T/src/flash" "$MOUNT_ROOT/$FLASH_SOURCE_NAME"; }
mapfile -t PLAN_KITEMS < <(kopia_items)
leave() { CLEANUP_DONE=yes; files_stop; targets_finish aborted; echo "result=${TGT_RESULT[$ID]:-} why=${TGT_OK[$ID]:-} codes=$(for i in "${WARN_ITEMS[@]}"; do printf '%s;' "${i%%$'\x1f'*}"; done) left=$(awk -v t="$T/targets/$ID" '$2 == t' /proc/mounts | wc -l)"; }
trap leave EXIT
trap 'exit 143' TERM
[[ ! -s "$T/pre.sh" ]] || source "$T/pre.sh"
# a test's rsync is the one that copies (and the second look, -n): the looks at what would be copied (files_size_from, -aAXn) are never its fault
if declare -F rsync >/dev/null; then eval "$(declare -f rsync | sed '1s/^rsync/_test_rsync/')"; rsync() { if [[ "$1" == -aAXn ]]; then command rsync "$@"; else _test_rsync "$@"; fi; }; fi
if [[ "${MODE:-step}" == "forget" ]]; then
    target_forget "$ID" "$UNIT" "${FOLDER:-}" "${STATES:-}"; echo "forget rc=$? why=$FG_WHY n=$FG_N left=$FG_LEFT"
elif [[ "${MODE:-step}" == "meant" ]]; then
    files_meant_say "$HOW" "$UNIT"
elif [[ "${MODE:-step}" == "seen" ]]; then
    files_seen_look; echo "seen rc=$?"
else
    [[ -n "${NO_SEEN:-}" ]] || files_seen_look
    files_meant_look
    target_files_phase "$ID"
fi
for i in "${WARN_ITEMS[@]}"; do printf 'item %s\n' "${i//$'\x1f'/ }"; done
echo "errors=${ERRORS:-0} warnings=${WARNINGS:-0}"

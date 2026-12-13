#!/bin/bash
# tools/lab/partner-snaps-lab.sh - what deleting a snapshot does to the partner transfers, for real (brief
# konzept-snapshotini/brief-partner-snaps.md). Runs ON USOTest4 as root, from a `git archive` copy in /tmp/uso-partner-snaps:
# real zfs, the engine's backup.sh and the real partner door of that copy; the "ssh" between them is a stand-in that
# starts the door as sshd's forced command would. Never in the package.
#
#   bash partner-snaps-lab.sh setup | run [label] | show | door <words> | as_office '<php>' | settings "<d w m>" | teardown
#
# Sender: cache/uso-lab-ps/maple/{docs,pics,UnraidSecretaryOffice}, mounted under /tmp/uso-ps-lab/mnt (never under /mnt).
# Receiver: disk2/UnraidSecretaryOffice-partners/5ab0c0de/... (made by the door; setup refuses when that parent is there
# already, teardown destroys it only while it holds nothing but the lab's pair). Each run waits for a minute of its own.
# A run with the door away: touch /tmp/uso-ps-lab/door.down. Deletions are made by hand (zfs destroy) between runs.
set -u
[[ $(id -u) == 0 && $(hostname) == USOTest4 ]] || { echo "USOTest4, root only"; exit 1; }
L=/tmp/uso-ps-lab
SRC=/tmp/uso-partner-snaps
ID=5ab0c0de
SP=cache/uso-lab-ps
RPOOL=disk2
RP=$RPOOL/UnraidSecretaryOffice-partners
DATA=$L/office/data/unraid-backup
ENVV="export PATH=$L/bin:\$PATH UB_DATA=$DATA UB_MNT=$L/mnt UB_BOOT=$L/boot UB_SHARES_CFG=$L/boot/config/shares UB_STAGE=$L/stage UB_DISKS_INI=$L/disks.ini UB_NOTIFY_BIN=$L/bin/notify UB_VAR_INI=$L/var.ini MNT=$L/mnt UB_PARTNER_DIR=$L/partners UB_ARRAY_LOOK=1 UB_PARTNER_ASK=10 UB_USONET_STATUS= LAB=$L"
say() { echo "== $*"; }

setup() {
    [[ -e $L ]] && { echo "$L exists - teardown first"; exit 1; }
    zfs list -H -o name "$SP" >/dev/null 2>&1 && { echo "$SP exists - teardown first"; exit 1; }
    zfs list -H -o name "$RP" >/dev/null 2>&1 && { echo "$RP exists already - not mine, stop"; exit 1; }
    mkdir -m 700 -p $L/{bin,mnt/user,boot/config/shares,stage,partners,office/data/partner,office/run} "$DATA/state"
    zfs create -o mountpoint=none -o canmount=off "$SP" || exit 1
    zfs create -o mountpoint=$L/mnt/maple "$SP/maple" || exit 1
    local s
    for s in docs pics UnraidSecretaryOffice; do zfs create "$SP/maple/$s" || exit 1; touch "$L/boot/config/shares/$s.cfg"; done
    mkdir -p $L/mnt/maple/UnraidSecretaryOffice/backup
    head -c 3000000 /dev/urandom > $L/mnt/maple/docs/a.bin
    head -c 3000000 /dev/urandom > $L/mnt/maple/pics/a.bin
    touch "$L/partners/$ID.key" "$L/partners/$ID.known"
    printf 'mdState="STARTED"\nfsState="Started"\n' > $L/var.ini
    printf '["cache"]\nname="cache"\nrotational="0"\nspundown="0"\nfsType="zfs"\n["disk2"]\nname="disk2"\nrotational="0"\nspundown="0"\nfsType="zfs"\n' > $L/disks.ini
    cat > $L/bin/docker <<'SH'
#!/bin/bash
case "$1" in info|version) exit 0 ;; ps) exit 0 ;; esac
exit 1
SH
    cat > $L/bin/virsh <<'SH'
#!/bin/bash
exit 0
SH
    printf '#!/bin/bash\nexit 1\n' > $L/bin/mount
    printf '#!/bin/bash\nexit 0\n' > $L/bin/umount
    printf '#!/bin/bash\n[[ "${@: -1}" == */user ]]\n' > $L/bin/mountpoint
    printf '#!/bin/bash\na="$*"; printf "%%s\\n" "${a//$'"'"'\\n'"'"'/ | }" >>"$LAB/notify.log"\n' > $L/bin/notify
    # ssh = the real door of the copy, started as sshd's forced command would (an empty environment)
    cat > $L/bin/ssh <<SH
#!/bin/bash
cmd="\${@: -1}"
echo "\$(date +%T) ssh \$cmd" >>$L/ssh.log
[[ -e $L/door.down ]] && { echo "ssh: connect to host 127.0.0.1 port 22: Connection refused" >&2; exit 255; }
exec env -i PATH=/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin HOME=/root LC_ALL=C SSH_ORIGINAL_COMMAND="\$cmd" \\
    SSH_CONNECTION="127.0.0.1 50000 127.0.0.1 22" OFFICE_DATA_DIR=$L/office/data OFFICE_RUN_DIR=$L/office/run OFFICE_VAR_INI=$L/var.ini \\
    OFFICE_DISKS_INI=$L/disks.ini php $SRC/agent/partner-door.php $ID
SH
    chmod 755 $L/bin/*
    settings "7 4 6"
    as_office 'partnerPairsWrite([["id" => "'$ID'", "name" => "labvault", "address" => "127.0.0.1", "port" => 22, "host_keys" => ["SHA256:" . str_repeat("A", 43)],
        "my_key" => "SHA256:" . str_repeat("B", 43), "their_key" => "SHA256:" . str_repeat("C", 43), "send" => ["rate_mbit" => 0],
        "receive" => ["pool" => "'$RPOOL'", "quota_gb" => 2, "retention" => "7 4 6", "wake" => true],
        "trust" => "mine", "paired" => time() - 60, "last_heard" => null, "last_answer" => null]], DATA_DIR . "/partner/pairs.json"); return partnerLookPairs(DATA_DIR . "/partner/pairs.json");'
    echo
    say "setup done"
}
settings() { # settings <"d w m" local retention>
    cat > "$DATA/settings.ini" <<INI
[general]
server = Lab
mount_root = $L/mnt/addons/UnraidSecretaryOffice/snapshots
view_root = $L/mnt/addons/UnraidSecretaryOffice/btrfs-snap
snap_prefix = uso-backup-
dumps_share = UnraidSecretaryOffice
min_free_gb = 0
[zfs]
retention = $1
[docker]
stop = none
[flash]
mode = off
[libvirt]
mode = off
[kopia]
enabled = no
[partner "$ID"]
name = labvault
address = 127.0.0.1
port = 22
rate_mbit = 0
[share "docs"]
mode = snapshot
partner = $ID
[share "pics"]
mode = snapshot
partner = $ID
[share "UnraidSecretaryOffice"]
mode = snapshot
INI
}
# the agent's functions as the lab's office (the tests' partnerTestAs())
as_office() {
    env -i PATH=/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin HOME=/root OFFICE_DATA_DIR=$L/office/data OFFICE_RUN_DIR=$L/office/run \
        OFFICE_VAR_INI=$L/var.ini OFFICE_DISKS_INI=$L/disks.ini OFFICE_PARTNER_FLASH=$L/partners OFFICE_PARTNER_AUTH_KEYS=$L/authorized_keys \
        USONET_FLASH=$L/usonet-flash USONET_RUN=$L/usonet-run OFFICE_PLACE_MNT=$L/no-mnt OFFICE_NOTIFY_BIN=$L/bin/notify \
        php -r 'define("AGENT_LIBRARY_ONLY", 1); define("OFFICE_WEB", "'$SRC'/public"); require "'$SRC'/agent/agent.php"; $GLOBALS["disksIni"] = getenv("OFFICE_DISKS_INI");
            try { $r = (function () { '"$1"' })(); } catch (Problem $e) { $r = ["problem" => $e->key, "params" => $e->params]; } echo json_encode($r, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";'
}
door() { SSH_X=1 $L/bin/ssh x "$*"; }
run() { # run [label]: one engine run in a minute of its own; adds a little data first
    local last now
    last=$(cat $L/last-minute 2>/dev/null || echo 0)
    while now=$(date +%Y%m%d%H%M); [[ $now == "$last" ]]; do sleep 2; done
    echo "$now" > $L/last-minute
    head -c 200000 /dev/urandom > "$L/mnt/maple/docs/f-$now.bin"; head -c 200000 /dev/urandom > "$L/mnt/maple/pics/f-$now.bin"
    say "run ${1:-} ($(date +%T))"
    bash -c "$ENVV; bash $SRC/backup/backup.sh </dev/null" > $L/run.out 2>&1; local rc=$?
    echo "   exit=$rc result=$(jq -r .result "$DATA/state/status.json") snapshot=$(jq -r .snapshot "$DATA/state/status.json")"
    jq -c '.partner | {done, skipped, failed}' "$DATA/state/status.json"
    grep -E ' -> labvault|sent:|not sent|Partner|bookmark|need_full|whole|put aside|WARN|ERROR' "$DATA/logs/latest.log" | sed 's/^/   log: /' | cut -c1-260
    return $rc
}
show() {
    say "sender"
    zfs list -H -t snapshot,bookmark -o name,used,written -r "$SP/maple/docs" "$SP/maple/pics" | sed 's/^/   /'
    say "receiver ($(zfs get -H -p -o value used "$RP/$ID" 2>/dev/null) bytes used of the pair's quota $(zfs get -H -p -o value quota "$RP/$ID" 2>/dev/null))"
    zfs list -H -t all -o name,used,refer -r "$RP" 2>/dev/null | sed 's/^/   /'
    say "partner-sent.json: $(jq -c . "$DATA/state/partner-sent.json" 2>/dev/null)"
    say "received: $(jq -c .units "$L/office/data/partner/received/$ID.json" 2>/dev/null)"
}
teardown() {
    local x
    zfs list -H -o name "$SP" >/dev/null 2>&1 && { zfs destroy -r "$SP" && say "destroyed $SP"; }
    if zfs list -H -o name "$RP" >/dev/null 2>&1; then
        x=$(zfs list -H -o name -d 1 "$RP" | grep -v -x -e "$RP" -e "$RP/$ID")
        if [[ -n $x ]]; then echo "$RP holds more than the lab's pair - NOT destroyed: $x"; else zfs destroy -r "$RP" && say "destroyed $RP"; fi
    fi
    [[ $L == /tmp/uso-ps-lab ]] && rm -rf --one-file-system "$L" && say "removed $L"
    test -c /dev/null && say "/dev/null is a device"
}
cmd=${1:-}; shift
case "$cmd" in setup|run|show|teardown|door|as_office|settings) "$cmd" "$@" ;; *) echo "setup | run [label] | show | door <words> | as_office <php> | settings <ret> | teardown"; exit 2 ;; esac

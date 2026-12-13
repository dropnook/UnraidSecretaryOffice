#!/bin/bash
# tools/lab/partner-snaps-lab.sh - what deleting a snapshot does to the partner transfers, for real (brief
# konzept-snapshotini/brief-partner-snaps.md). Runs ON USOTest4 as root, from a `git archive` copy in /tmp/uso-partner-snaps:
# real zfs, the engine's backup.sh and the real partner door of that copy; the "ssh" between them is a stand-in that
# starts the door as sshd's forced command would. Never in the package.
#
#   [ENG=old|new] [DOOR=old|new] bash partner-snaps-lab.sh matrix          every case in a row, each said as it went
#   bash partner-snaps-lab.sh hers                                         the same through Ms. Snapshotini's own actions
#   bash partner-snaps-lab.sh setup | run [label] | show | door <words> | as_office '<php>' | settings "<d w m>" | clock <when> | day | teardown
#
# Sender: cache/uso-lab-ps/maple/{docs,pics,UnraidSecretaryOffice}, mounted under /tmp/uso-ps-lab/mnt (never under /mnt).
# Receiver: disk2/UnraidSecretaryOffice-partners/5ab0c0de/... (made by the door; setup refuses when that parent is there
# already, teardown destroys it only while it holds nothing but the lab's pair). Each run waits for a minute of its own.
# A run with the door away: touch /tmp/uso-ps-lab/door.down. Deletions are made by hand (zfs destroy) between runs.
set -u
[[ $(id -u) == 0 && $(hostname) == USOTest4 ]] || { echo "USOTest4, root only"; exit 1; }
L=/tmp/uso-ps-lab
SRC=/tmp/uso-partner-snaps                 # this branch
OLD=/tmp/uso-partner-snaps-old             # the state before it (git archive of the commit the branch stands on)
ENG=${ENG:-new}; DOOR=${DOOR:-new}         # which engine sends, which door receives: new | old
src_of() { [[ $1 == old ]] && echo "$OLD" || echo "$SRC"; }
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
echo "\$(/bin/date +%T) ssh \$cmd" >>$L/ssh.log
[[ -e $L/door.down ]] && { echo "ssh: connect to host 127.0.0.1 port 22: Connection refused" >&2; exit 255; }
door() { exec env -i PATH=/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin HOME=/root LC_ALL=C SSH_ORIGINAL_COMMAND="\$cmd" \\
    SSH_CONNECTION="127.0.0.1 50000 127.0.0.1 22" OFFICE_DATA_DIR=$L/office/data OFFICE_RUN_DIR=$L/office/run OFFICE_VAR_INI=$L/var.ini \\
    OFFICE_DISKS_INI=$L/disks.ini php "\$(cat $L/door.src 2>/dev/null || echo $SRC)/agent/partner-door.php" $ID; }
# door.cut "<unit> <bytes>": the link breaks after so many bytes of that unit's stream (once)
if [[ \$cmd == recv\ * && -s $L/door.cut ]] && read -r cu cb <$L/door.cut && [[ \$cmd == "recv \$cu "* ]]; then
    rm -f $L/door.cut
    head -c "\$cb" | door
    exit 255
fi
door
SH
    # the engine's clock: the tests' own `date` stand-in (tests/run.php testsClock()), read from $L/clock
    sed -n "/^function testsClock(/,/^SH));/p" $SRC/tests/run.php | sed -n "/<<<'SH'/,/^SH));/p" | sed '1d;$d' \
        | sed -e "s|@REAL@|/bin/date|" -e "s|@CLOCK@|$L/clock|" > $L/bin/date
    grep -q 'CLOCK=' $L/bin/date || { echo "the clock stand-in could not be made"; exit 1; }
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
door() { echo "$(src_of "$DOOR")" > $L/door.src; $L/bin/ssh x "$*"; }
clock() { # clock <date -d words, e.g. "2027-01-08 03:00">: the engine's time from now on (it runs on from there)
    echo "$(/bin/date -d "$1" +%s) $(/bin/date +%s)" > $L/clock.new && mv $L/clock.new $L/clock
}
day() { clock "$(/bin/date -d "@$(( $(cut -d" " -f1 $L/clock) / 86400 * 86400 + 86400 * ${1:-1} + 7200 ))" "+%Y-%m-%d 03:00")"; }   # the next day (or +n), 03:00
run() { # run [label]: one engine run in a minute of its own; adds a little data first
    local last now
    last=$(cat $L/last-minute 2>/dev/null || echo 0)
    while now=$($L/bin/date +%Y%m%d%H%M); [[ $now == "$last" ]]; do sleep 2; done
    echo "$now" > $L/last-minute
    head -c 200000 /dev/urandom > "$L/mnt/maple/docs/f-$now.bin"; head -c 200000 /dev/urandom > "$L/mnt/maple/pics/f-$now.bin"
    say "run ${1:-} ($(date +%T))"
    echo "$(src_of "$DOOR")" > $L/door.src
    bash -c "$ENVV; bash $(src_of "$ENG")/backup/backup.sh </dev/null" > $L/run.out 2>&1; local rc=$?
    echo "   exit=$rc result=$(jq -r .result "$DATA/state/status.json") snapshot=$(jq -r '.snapshot | sub("uso-backup-"; "")' "$DATA/state/status.json") engine=$ENG door=$DOOR"
    jq -r '.partner | ((.done // [])[] | "   \(.unit): SENT \(if .resumed then "resumed" elif .from == null then "WHOLE" else "from " + (.from | sub("uso-backup-"; "")) end) (\(.bytes) bytes)"),
        ((.skipped // [])[] | "   \(.unit): skipped \(.why)"), ((.failed // [])[] | "   \(.unit): FAILED \(.why)")' "$DATA/state/status.json"
    [[ -n ${V:-} ]] && grep -E ' -> labvault|not sent|bookmark|nothing to build|put aside|WARN|ERROR' "$DATA/logs/latest.log" | sed 's/^/   log: /' | cut -c1-300
    grep -E 'WARNING: Partner' "$DATA/logs/latest.log" | sed 's/^.*WARNING: /   warn: /' | cut -c1-330
    return 0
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
rsn() { zfs list -H -t snapshot -o name -s createtxg -d 1 "$RP/$ID/share-$1" 2>/dev/null | sed 's/.*@uso-backup-//' | paste -sd' '; }    # the receiver's snapshots of a unit
ssn() { zfs list -H -t snapshot -o name -s createtxg -d 1 "$SP/maple/$1" 2>/dev/null | sed 's/.*@uso-backup-//' | paste -sd' '; }          # the sender's
rdel() { local u=$1 n; shift; for n in "$@"; do zfs destroy "$RP/$ID/share-$u@uso-backup-$n" && echo "   deleted at the receiver: $u@$n"; done; }
sdel() { local u=$1 n; shift; for n in "$@"; do zfs destroy "$SP/maple/$u@uso-backup-$n" && echo "   deleted at the sender: $u@$n"; done; }
asides() { zfs list -H -o name,used -d 1 "$RP/$ID" 2>/dev/null | grep '\.old-' | sed 's/^/   aside: /'; }
last() { tr ' ' '\n' <<<"$1" | tail -n "${2:-1}" | head -n 1; }
# the cases of the first lab (2026-12-13) and three more, each said as it is - with ENG and DOOR as given
matrix() {
    local a b
    setup >/dev/null || exit 1
    clock "2027-01-01 03:00"
    say "base: four runs, both sides hold four"
    for a in 1 2 3 4; do run base$a >/dev/null; day; done
    echo "   docs: sender [$(ssn docs)] receiver [$(rsn docs)]"
    say "1 receiver: an old one of several (docs) - 2 receiver: its newest (pics)"
    rdel docs "$(last "$(rsn docs)" 4)"; rdel pics "$(last "$(rsn pics)")"
    run c1+c2; day
    say "3 the run after (pics a second time)"
    run c3; day
    say "4 sender: an old one (docs)"
    sdel docs "$(last "$(ssn docs)" 4)"
    run c4; day
    say "5 the door away for one run, then sender: the shared one of docs (not the newest here; older ones both have remain)"
    touch $L/door.down; run c5 >/dev/null; rm -f $L/door.down; day
    echo "   partner-sent says docs: $(jq -r ".[\"$ID\"][\"share:docs\"].snap" "$DATA/state/partner-sent.json")   sender [$(ssn docs)]"
    sdel docs "$(jq -r ".[\"$ID\"][\"share:docs\"].snap | sub(\"uso-backup-\"; \"\")" "$DATA/state/partner-sent.json")"
    run c5; day
    say "6 the run after"
    run c6; day
    say "7 a broken-off transfer of pics (the link lost after 100 kB), the next run goes on"
    head -c 3000000 /dev/urandom > $L/mnt/maple/pics/big-$(cut -d' ' -f1 $L/clock).bin
    echo "share:pics 100000" > $L/door.cut
    run c7-cut; day
    echo "   token at the receiver: $(zfs get -H -o value receive_resume_token "$RP/$ID/share-pics" | cut -c1-24)"
    run c7-resume; day
    say "8 broken off again (docs) - and the snapshot it builds on deleted at the sender before the next run"
    head -c 3000000 /dev/urandom > $L/mnt/maple/docs/big-$(cut -d' ' -f1 $L/clock).bin
    echo "share:docs 100000" > $L/door.cut
    a=$(jq -r ".[\"$ID\"][\"share:docs\"].snap | sub(\"uso-backup-\"; \"\")" "$DATA/state/partner-sent.json")
    run c8-cut; day
    sdel docs "$a"
    run c8-resume; day
    run c8-after; day
    say "9 receiver lost its newest of pics AND the sender the one before it: nothing to build on"
    b=$(last "$(rsn pics)" 2); rdel pics "$(last "$(rsn pics)")"; sdel pics "$b"
    # the bookmark is of the deleted newest: not what the receiver holds as its newest now
    run c9; day
    asides
    say "10 receiver: every snapshot of docs (the last one too)"
    # shellcheck disable=SC2046
    rdel docs $(rsn docs)
    run c10; day
    asides
    say "11 a retention with weekly keeps (2 2 0) after failed sends: Fri-Mon sent, Tue-Thu the door away, Fri back"
    settings "2 2 0"
    clock "2027-02-05 03:00"; run fri; day; run sat; day; run sun; day; run mon; day
    touch $L/door.down; run tue >/dev/null; day; run wed >/dev/null; day; run thu >/dev/null; day; rm -f $L/door.down
    echo "   docs: sender [$(ssn docs)]"; echo "         receiver [$(rsn docs)]"
    run fri2; day
    run sat2
    echo "   docs: sender [$(ssn docs)]"; echo "         receiver [$(rsn docs)]"
    say "the door's log (what it did by itself)"
    grep -E 'put back|aside|base_not_newest|copy_changed|aborted' $L/office/data/partner/door.log | cut -c1-230 | sed 's/^/   /'
    say "unsupported date calls: $(cat $L/clock.unsupported 2>/dev/null | wc -l)"
}
# her <action> <dataset@snapshot> [true]: Ms. Snapshotini's own action of this branch on the lab's office (delete with or
# without partner_ok, base) - a real scan of this server's pools (read only), the lab's pairs, settings and records
her() {
    local act=$1 full=$2 ok=${3:-false}
    as_office '$GLOBALS["snapshotEngine"] = ["hired" => true];
        $id = "zfs:'"$full"'";
        $r = $GLOBALS["desks"]["snapshot"]["actions"]["'"$act"'"]('"$([[ $act == base ]] && echo '["id" => $id]' || echo '["ids" => [$id], "unmount" => false, "wake" => false, "partner_ok" => '"$ok"']')"');
        return array_diff_key($r, ["state" => 1]);' | jq -c '{deleted, failures: [(.failures // [])[] | .key], partners, problem} | with_entries(select(.value != null))' | sed 's/^/   her: /'
}
# what the page's words promise, on the real thing: her refusals and what each deletion does to the next transfer
hers() {
    local a n
    setup >/dev/null || exit 1
    clock "2027-03-01 03:00"
    say "base: four runs"
    for a in 1 2 3 4; do run base$a >/dev/null; day; done
    echo "   pics: sender [$(ssn pics)] receiver [$(rsn pics)]"
    say "A a partner's copy, its newest: without the tick, with it - then a run"
    n=$(last "$(rsn pics)")
    her delete "$RP/$ID/share-pics@uso-backup-$n"
    her delete "$RP/$ID/share-pics@uso-backup-$n" true
    run A; day
    say "B a partner's copy down to its last one"
    for n in $(rsn docs); do her delete "$RP/$ID/share-docs@uso-backup-$n" true; done
    echo "   docs at the receiver: [$(rsn docs)]"
    run B; day
    say "C an interrupted transfer waits on the copy (pics): nothing of it goes; after the next run it does"
    head -c 3000000 /dev/urandom > $L/mnt/maple/pics/big.bin
    echo "share:pics 100000" > $L/door.cut
    run C-cut; day
    her delete "$RP/$ID/share-pics@uso-backup-$(last "$(rsn pics)" 2)" true
    run C-resume; day
    her delete "$RP/$ID/share-pics@uso-backup-$(last "$(rsn pics)" 3)" true
    say "D the one a partner builds on (docs; the door away for one run): the look, without the note, with it - then a run"
    touch $L/door.down; run D-down >/dev/null; rm -f $L/door.down; day
    n=$(jq -r ".[\"$ID\"][\"share:docs\"].snap" "$DATA/state/partner-sent.json")
    her base "$SP/maple/docs@$n"
    her delete "$SP/maple/docs@$n"
    her delete "$SP/maple/docs@$n" true
    run D; day
    say "E the same without the engine's bookmark (destroyed by hand): the look says so - then a run"
    touch $L/door.down; run E-down >/dev/null; rm -f $L/door.down; day
    n=$(jq -r ".[\"$ID\"][\"share:docs\"].snap" "$DATA/state/partner-sent.json")
    zfs destroy "$SP/maple/docs#uso-partner-$ID" && echo "   the bookmark destroyed by hand"
    her base "$SP/maple/docs@$n"
    her delete "$SP/maple/docs@$n" true
    run E; day
    asides
    say "the door's log"
    grep -E 'put back|aside|base_not|copy_changed|aborted|refused' $L/office/data/partner/door.log | cut -c1-230 | sed 's/^/   /'
}
case "$cmd" in setup|run|show|teardown|door|as_office|settings|clock|day|matrix|rsn|ssn|rdel|sdel|asides|her|hers) "$cmd" "$@" ;; *) echo "setup | run [label] | show | door <words> | as_office <php> | settings <ret> | clock <when> | day [n] | matrix | teardown   (ENG=old|new DOOR=old|new)"; exit 2 ;; esac

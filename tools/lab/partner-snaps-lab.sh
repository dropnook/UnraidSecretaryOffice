#!/bin/bash
# tools/lab/partner-snaps-lab.sh - what deleting a snapshot does to the partner transfers, for real (brief
# konzept-snapshotini/brief-partner-snaps.md). Runs ON USOTest4 as root, from a `git archive` copy in /tmp/uso-partner-snaps:
# real zfs, the engine's backup.sh and the real partner door of that copy; the "ssh" between them is a stand-in that
# starts the door as sshd's forced command would. Never in the package.
#
#   [ENG=old|new] [DOOR=old|new] bash partner-snaps-lab.sh matrix          every case in a row, each said as it went
#   bash partner-snaps-lab.sh hers                                         the same through Ms. Snapshotini's own actions
#   [ENG=..] [DOOR=..] bash partner-snaps-lab.sh more                      the second reader's cases (another tool's snapshot on the
#                                                                          copy, a quiet run, a clock once wrong, written by hand ...)
#   [ENG=..] [DOOR=..] bash partner-snaps-lab.sh room                      whole without room under the partner's quota: three runs
#   [ENG=..] [DOOR=..] bash partner-snaps-lab.sh sizes [case ..]           whole, when the stream's size isn't what it takes there:
#                                                                          log text off/lz4, off/zstd, lz4/lz4, zstd/zstd, off/off, small files
#   [ENG=..] [DOOR=..] bash partner-snaps-lab.sh broken [case ..]          a broken-off transfer: its snapshot here, renamed, gone ...
#   bash partner-snaps-lab.sh gate | quota | vol | two                     her gate (a door at work, a restore ticket), a full quota,
#                                                                          a VM's volume as the copy, two partners on one dataset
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
WAS=/tmp/uso-partner-snaps-was             # ENG=was / DOOR=was: an earlier commit of this branch (a case red before)
OLD=/tmp/uso-partner-snaps-old             # the state before it (git archive of the commit the branch stands on)
ENG=${ENG:-new}; DOOR=${DOOR:-new}         # which engine sends, which door receives: new | old
src_of() { case $1 in old) echo "$OLD" ;; was) echo "$WAS" ;; *) echo "$SRC" ;; esac; }
ID=5ab0c0de
ID2=5ab0c0df                               # a second partner of the same sender (two)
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
    touch "$L/partners/$ID.key" "$L/partners/$ID.known" "$L/partners/$ID2.key" "$L/partners/$ID2.known"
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
pid=$ID; [[ "\$*" =~ /([0-9a-f]{8})\\.key ]] && pid="\${BASH_REMATCH[1]}"       # whose door line: the key the engine comes with
[[ -e $L/door.down.\$pid ]] && { echo "ssh: connect to host 127.0.0.1 port 22: Connection refused" >&2; exit 255; }
door() { env -i PATH=/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin HOME=/root LC_ALL=C SSH_ORIGINAL_COMMAND="\$cmd" \\
    SSH_CONNECTION="127.0.0.1 50000 127.0.0.1 22" OFFICE_DATA_DIR=$L/office/data OFFICE_RUN_DIR=$L/office/run OFFICE_VAR_INI=$L/var.ini \\
    OFFICE_DISKS_INI=$L/disks.ini php "\$(cat $L/door.src 2>/dev/null || echo $SRC)/agent/partner-door.php" "\$pid"; }
# door.list "<jq program>": this door's answer to «list share:docs» goes through it (a clock once wrong at the sender)
if [[ \$cmd == "list share:docs" && -s $L/door.list ]]; then door | jq -c "\$(cat $L/door.list)"; exit 0; fi
# door.cut "<unit> <bytes>": the link breaks after so many bytes of that unit's stream (once)
if [[ \$cmd == recv\ * && -s $L/door.cut ]] && read -r cu cb <$L/door.cut && [[ \$cmd == "recv \$cu "* ]]; then
    rm -f $L/door.cut
    head -c "\$cb" | door
    exit 255
fi
door
exit \$?
SH
    # the engine's clock: the tests' own `date` stand-in (tests/run.php testsClock()), read from $L/clock
    sed -n "/^function testsClock(/,/^SH));/p" $SRC/tests/run.php | sed -n "/<<<'SH'/,/^SH));/p" | sed '1d;$d' \
        | sed -e "s|@REAL@|/bin/date|" -e "s|@CLOCK@|$L/clock|" > $L/bin/date
    grep -q 'CLOCK=' $L/bin/date || { echo "the clock stand-in could not be made"; exit 1; }
    chmod 755 $L/bin/*
    settings "7 4 6"
    pairs 2
    echo
    say "setup done"
}
# pairs <quota GB of the first>: the lab's two pairs, both kept on $RPOOL
pairs() {
    as_office '$p = fn ($id, $name, $q, $k) => ["id" => $id, "name" => $name, "address" => "127.0.0.1", "port" => 22, "host_keys" => ["SHA256:" . str_repeat("A", 43)],
        "my_key" => "SHA256:" . str_repeat($k, 43), "their_key" => "SHA256:" . str_repeat(strtolower($k), 43), "send" => ["rate_mbit" => 0],
        "receive" => ["pool" => "'$RPOOL'", "quota_gb" => $q, "retention" => "7 4 6", "wake" => true],
        "trust" => "mine", "paired" => time() - 60, "last_heard" => null, "last_answer" => null];
        partnerPairsWrite([$p("'$ID'", "labvault", '"$1"', "B"), $p("'$ID2'", "labattic", 2, "D")], DATA_DIR . "/partner/pairs.json"); return count(partnerLookPairs(DATA_DIR . "/partner/pairs.json"));'
}
settings() { # settings <"d w m" local retention> [two: docs goes to both partners]
    local also=""
    [[ ${2:-} == two ]] && also="partner = $ID2"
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
[partner "$ID2"]
name = labattic
address = 127.0.0.1
port = 22
rate_mbit = 0
[share "docs"]
mode = snapshot
partner = $ID
$also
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
    [[ -n ${NODATA:-} ]] || { head -c 200000 /dev/urandom > "$L/mnt/maple/docs/f-$now.bin"; head -c 200000 /dev/urandom > "$L/mnt/maple/pics/f-$now.bin"; }
    say "run ${1:-} ($(date +%T))"
    echo "$(src_of "$DOOR")" > $L/door.src
    bash -c "$ENVV; bash $(src_of "$ENG")/backup/backup.sh </dev/null" > $L/run.out 2>&1; local rc=$?
    echo "   exit=$rc result=$(jq -r .result "$DATA/state/status.json") snapshot=$(jq -r '.snapshot | sub("uso-backup-"; "")' "$DATA/state/status.json") engine=$ENG door=$DOOR"
    jq -r '.partner | ((.done // [])[] | "   \(.id[-2:]) \(.unit): SENT \(if .resumed then "resumed" elif .from == null then "WHOLE" else "from " + (.from | sub("uso-backup-"; "")) end) (\(.bytes) bytes)"),
        ((.skipped // [])[] | "   \(.id[-2:]) \(.unit): skipped \(.why)"), ((.failed // [])[] | "   \(.id[-2:]) \(.unit): FAILED \(.why)")' "$DATA/state/status.json"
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
        x=$(zfs list -H -o name -d 1 "$RP" | grep -v -x -e "$RP" -e "$RP/$ID" -e "$RP/$ID2")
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
    rdel docs "$(last "$(rsn docs)" 4)"; hdel pics "$(last "$(rsn pics)")"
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
    b=$(last "$(rsn pics)" 2); hdel pics "$(last "$(rsn pics)")"; sdel pics "$b"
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
    doorlog
    say "unsupported date calls: $(cat $L/clock.unsupported 2>/dev/null | wc -l)"
}
doorlog() { grep -E 'put back|aside|base_not_newest|copy_changed|left as it is|to discard|aborted' $L/office/data/partner/door.log | cut -c1-330 | sed 's/^/   /'; }
# her «Delete…» of a partner's copy, with the tick (the current branch's agent, whatever door receives)
hdel() { local u=$1 n; shift; for n in "$@"; do her delete "$RP/$ID/share-$u@uso-backup-$n" true; done; }
fresh() {
    local i
    [[ -s $L/office/data/partner/door.log ]] && doorlog | sed 's/^   /   door.log: /'
    for i in 1 2 3; do teardown >$L.teardown 2>&1; [[ ! -e $L ]] && ! zfs list -H -o name "$SP" >/dev/null 2>&1 && break; sleep 5; done     # a dataset still busy for a moment
    [[ -e $L ]] && { echo "   teardown failed:"; sed 's/^/   /' $L.teardown; }
    rm -f $L.teardown
    setup >/dev/null || exit 1; clock "2027-01-01 03:00"; local a e=$ENG d=$DOOR; ENG=old DOOR=old; for a in 1 2 3; do run b$a >/dev/null; day; done; ENG=$e DOOR=$d; echo "   three runs (old engine, old door): receiver docs [$(rsn docs)]"; }
dg() { grep -E "docs: |warn:"; }
# the second reader's cases (review-partner.md F1-F3, F6, F7, F9), each on a fresh pair; ENG and DOOR as given
more() {
    local n b f ds=$RP/$ID/share-docs
    say "F1 another tool's snapshot on the unchanged copy, two runs"
    fresh; zfs snapshot "$ds@autosnap_x"; run a | dg; day; run b | dg; day
    say "F1 [.. autosnap S], her «Delete» of S (the engine's newest; the most recent of the dataset), then a run"
    zfs snapshot "$ds@autosnap_y"; run d | dg; day; hdel docs "$(last "$(rsn docs | tr ' ' '\n' | grep -v autosnap | paste -sd' ')")"; run e | dg; day
    say "F7 the copy down to the engine's last one, another tool's still there"
    for n in $(rsn docs | tr ' ' '\n' | grep -v autosnap); do hdel docs "$n"; done; echo "   receiver docs [$(rsn docs)]"
    say "F1 a quiet run, then the sender loses the last one sent (the bookmark stays)"
    fresh; NODATA=1 run quiet | dg; day; touch $L/door.down; run down >/dev/null; rm -f $L/door.down; day
    sdel docs "$(jq -r ".[\"$ID\"][\"share:docs\"].snap | sub(\"uso-backup-\"; \"\")" "$DATA/state/partner-sent.json")"; run after | dg
    say "F6 a quiet run, then the sender loses the last one sent AND its bookmark"
    fresh; NODATA=1 run quiet | dg; day
    zfs destroy "$SP/maple/docs#uso-partner-$ID"; sdel docs "$(last "$(ssn docs)")"; run after | dg; asides
    say "F6 the same after a run that brought something (nothing to build on: whole, the copy put aside)"
    fresh; run loud | dg; day
    zfs destroy "$SP/maple/docs#uso-partner-$ID"; sdel docs "$(last "$(ssn docs)")"; run after | dg; asides
    say "F2 a clock once wrong at the sender (the second one's creation 30,000,000 s ahead in the door's list)"
    fresh; n=$(last "$(rsn docs)" 2)
    echo ".snaps |= (map(if .name == \"uso-backup-$n\" then .creation += 30000000 else . end)$([[ $DOOR == old ]] && echo ' | sort_by(.creation)'))" > $L/door.list
    run c | dg; day; run c2 | dg; rm -f $L/door.list
    say "F3 written into the copy by hand (mount -o rw), no snapshot deleted: the file must stay"
    fresh; mkdir -p $L/m; /bin/mount -t zfs -o rw "$ds" $L/m; echo x > $L/m/BY-HAND.txt; /bin/umount $L/m
    echo "   readonly=$(zfs get -H -o value,source readonly "$ds" | tr '\t' ' ') written=$(zfs get -Hp -o value written "$ds")"
    run hand | dg; /bin/mount -t zfs -o ro "$ds" $L/m; ls $L/m/BY-HAND.txt 2>&1 | sed 's/^/   still there: /'; /bin/umount $L/m
    say "F3 written by hand AND then her «Delete» of the newest: refused, the file must stay"
    hdel docs "$(last "$(rsn docs)")"; echo "   receiver docs [$(rsn docs)]"
    day; run hand2 | dg; /bin/mount -t zfs -o ro "$ds" $L/m; ls $L/m/BY-HAND.txt 2>&1 | sed 's/^/   still there: /'; /bin/umount $L/m
    say "F3 the newest destroyed by hand (zfs destroy): the door leaves the copy as it is"
    fresh; rdel docs "$(last "$(rsn docs)")"; run byhand | dg
    say "S1 her «Delete» of the newest, then of the one before it: the head back at once each time, then a run"
    fresh; b=$(zfs get -Hp -o value used "$RP/$ID"); hdel docs "$(last "$(rsn docs)")"; echo "   used $b -> $(zfs get -Hp -o value used "$RP/$ID"), beyond its most recent snapshot: $(zfs get -Hp -o value written "$ds")"
    hdel docs "$(last "$(rsn docs)")"; echo "   beyond its most recent snapshot: $(zfs get -Hp -o value written "$ds") [$(rsn docs)]"
    run two | dg; echo "   receiver docs [$(rsn docs)]"
    say "S1 her «Delete» of the newest, then a person overwrites a file of the copy in place (200,000 bytes, the same size): the edit must stay"
    fresh; mkdir -p $L/m; hdel docs "$(last "$(rsn docs)")"; /bin/mount -t zfs -o rw "$ds" $L/m; f=$(ls $L/m/f-*.bin | tail -1)
    head -c 200000 /dev/urandom > $L/mine; dd if=$L/mine of="$f" bs=200000 count=1 conv=notrunc 2>/dev/null; /bin/umount $L/m
    echo "   readonly=$(zfs get -H -o value readonly "$ds") beyond its most recent snapshot: $(zfs get -Hp -o value written "$ds")"
    run inplace | dg; day; run inplace2 | dg
    /bin/mount -t zfs -o ro "$ds" $L/m; cmp -s "$L/m/$(basename "$f")" $L/mine && echo "   THE PERSON'S EDIT IS THERE" || echo "   THE PERSON'S EDIT IS GONE"; /bin/umount $L/m
    say "F9 a ZFS bookmark of the newest on the copy: her «Delete» of that newest refused; the bookmark destroyed: it goes, a run"
    fresh; n=$(last "$(rsn docs)"); zfs bookmark "$ds@uso-backup-$n" "$ds#othertool"; hdel docs "$n"; run mark | dg; day
    zfs destroy "$ds#othertool"; hdel docs "$n"; run nomark | dg
    say "F5 the sender keeps two; her «Delete» of the copy's two newest, one after the other"
    fresh; settings "2 0 0"; for n in 1 2 3; do run r$n >/dev/null; day; done; echo "   sender [$(ssn docs)] receiver [$(rsn docs)]"
    hdel docs "$(last "$(rsn docs)")"; hdel docs "$(last "$(rsn docs)")"; run after | dg; asides
    say "the door's log"; doorlog
    teardown
}
# her gate: a door at work on the dataset for somebody else (a ticket's send-back), an open restore ticket
gate() {
    local n ds=$RP/$ID/share-docs pid
    ENG=new DOOR=new; fresh; n=$(last "$(rsn docs)" 2)
    say "a living door process on this dataset that holds neither the unit's nor the pair's lock (a ticket's send-back)"
    sleep 300 & pid=$!
    printf '{"pid":%s,"pair":"0a0b0c0d","unit":"share:docs","snap":"uso-backup-%s","dataset":"%s","since":1,"children":[],"send_back":true}' "$pid" "$n" "$ds" > $L/office/run/partner/door-$pid.json
    chmod 600 $L/office/run/partner/door-$pid.json
    hdel docs "$n"; kill $pid; rm -f $L/office/run/partner/door-$pid.json
    say "a restore ticket for this pair's copies, open"
    as_office 'partnerTicketsWrite([["id" => "0a0b0c0d", "of" => "'$ID'", "name" => "NewTower", "address" => "127.0.0.1", "from" => "127.0.0.1", "key" => "SHA256:" . str_repeat("E", 43),
        "created" => time() - 3600, "expires" => time() + 6 * 86400, "units" => ["share:docs"]]]); return count(partnerTickets());'
    hdel docs "$n"
    as_office '$GLOBALS["snapshotEngine"] = ["hired" => true]; $r = $GLOBALS["desks"]["snapshot"]["actions"]["delete"](["ids" => ["zfs:'"$ds@uso-backup-$n"'"], "unmount" => false, "wake" => false, "partner_ok" => true]); return $r["failures"][0]["params"] ?? null;'
    say "the ticket taken back: it goes"
    as_office 'partnerTicketsWrite([]); return count(partnerTickets());'; hdel docs "$n"; echo "   receiver docs [$(rsn docs)]"
    say "mounted by somebody: never unmounted by her"
    n=$(last "$(rsn docs)" 2); mkdir -p $L/m; /bin/mount -t zfs "$ds@uso-backup-$n" $L/m
    as_office '$GLOBALS["snapshotEngine"] = ["hired" => true]; $r = $GLOBALS["desks"]["snapshot"]["actions"]["delete"](["ids" => ["zfs:'"$ds@uso-backup-$n"'"], "unmount" => true, "wake" => false, "partner_ok" => true]); return ["deleted" => $r["deleted"] ?? null, "failures" => array_column($r["failures"] ?? [], "key")];'
    /bin/umount $L/m; echo "   receiver docs [$(rsn docs)]"
    teardown
}
# F8: a pair at its quota because of one big snapshot; her «Delete» of it frees the space at once (the head goes back with
# it) - the next run sends every unit, also the one whose turn comes before that copy's
quota() {
    local ds=$RP/$ID/share-docs
    ENG=new DOOR=new; fresh
    head -c 1200000000 /dev/urandom > $L/mnt/maple/docs/huge.bin; run huge | grep share:; day; rm -f $L/mnt/maple/docs/huge.bin
    pairs 1 >/dev/null; echo "   the rule lowered to 1 GB; used $(zfs get -Hp -o value used "$RP/$ID")"
    run full | grep -E "share:|warn:"; day
    hdel docs "$(last "$(rsn docs)")"; sync; sleep 6; echo "   after her «Delete» of the big one: used $(zfs get -Hp -o value used "$RP/$ID")"
    run after | grep -E "share:|warn:"; echo "   used $(zfs get -Hp -o value used "$RP/$ID") receiver docs [$(rsn docs)]"
    doorlog; teardown
}
# S2: whole without room - 600 MB kept, the rule 1 GB, the sender loses the last one sent and its bookmark; three runs,
# then what a restore from this partner would find
room() {
    local a ds=$RP/$ID/share-docs e=$ENG d=$DOOR
    teardown >/dev/null 2>&1; setup >/dev/null || exit 1; pairs 1 >/dev/null; clock "2027-01-01 03:00"
    head -c 600000000 /dev/urandom > $L/mnt/maple/docs/big.bin
    ENG=old DOOR=old; for a in 1 2 3; do run b$a >/dev/null; day; done; ENG=$e DOOR=$d
    echo "   before: receiver docs [$(rsn docs)] used $(zfs get -Hp -o value used "$RP/$ID")"
    zfs destroy "$SP/maple/docs#uso-partner-$ID"; sdel docs "$(last "$(ssn docs)")"
    for a in 1 2 3; do run n$a | grep -E "docs: |warn:"; day; done
    echo "   used $(zfs get -Hp -o value used "$RP/$ID")"; asides
    echo "   what a restore from this partner finds: $(door list share:docs | jq -c '[.snaps[].name | sub("uso-backup-"; "")]')"
    say "the quota raised to 2 GB: a run"
    pairs 2 >/dev/null; run raised | grep -E "docs: |warn:"; asides
    doorlog; teardown
}
finds() { echo "   what a restore from this partner finds: $(door list share:docs | jq -c '[.snaps[].name | sub("uso-backup-"; "")]')   used $(zfs get -Hp -o value used "$RP/$ID")"; asides; }
logtext() { php -r 'mt_srand(5);$w=["GET","POST","error","warning","kernel","docker0","nginx","/mnt/user/appdata","connection","refused"];$n=0;while($n<(int)$argv[1]){$l=date("Y-m-d H:i:s",1700000000+($n>>7))." host ".$w[mt_rand(0,9)]." ".$w[mt_rand(0,9)]." id=".mt_rand()." ".$w[mt_rand(0,9)]."\n";$n+=strlen($l);echo $l;}' "$1"; }
# the third reader's T1: a pair with a quota of 1 GB, two runs with old/old, then the sender has nothing in common any more
# (its snapshots and its bookmark gone): two runs with ENG and DOOR. off-lz4: compression at the sender - at the partner
sizes() {
    local c i e=$ENG d=$DOOR
    for c in ${*:-off-lz4 off-zstd lz4-lz4 zstd-zstd off-off small}; do
        teardown >/dev/null 2>&1; setup >/dev/null || exit 1; pairs 1 >/dev/null; clock "2027-01-01 03:00"
        ENG=old DOOR=old; run b0 >/dev/null; day
        if [[ $c == small ]]; then
            php -r 'chdir($argv[1]);for($i=0;$i<130000;$i++){if($i%1000==0)mkdir("d".$i);file_put_contents("d".($i-$i%1000)."/f$i",random_bytes(1500));}' $L/mnt/maple/docs
        else
            zfs set compression="${c%-*}" "$SP/maple/docs"; zfs set compression="${c#*-}" "$RP"
            for i in 1 2 3 4; do logtext 200000000 > $L/mnt/maple/docs/t$i.log; done
        fi
        run b1 >/dev/null; day; run b2 >/dev/null; day; ENG=$e DOOR=$d
        say "$c ($ENG/$DOOR): the copy takes $(zfs get -Hp -o value referenced "$RP/$ID/share-docs"), the sender's $(zfs get -Hp -o value referenced "$SP/maple/docs"), the stream's estimate $(zfs send -nP -L -c "$SP/maple/docs@uso-backup-$(last "$(ssn docs)")" | awk '$1 == "size" { print $2 }'), used $(zfs get -Hp -o value used "$RP/$ID") of 1 GB"
        zfs destroy "$SP/maple/docs#uso-partner-$ID"; sdel docs $(ssn docs) >/dev/null
        for i in 1 2; do run n$i | dg | cut -c1-300; day; done; finds; teardown >/dev/null
    done
}
# a transfer of docs broken off after 300 MB (old/old), then two runs with ENG and DOOR. here: nothing else happened; renamed:
# its snapshot got another name by hand; gone: its snapshot deleted at the sender; alone: gone, and nothing in common any
# more either; moved: the dataset under another name (its pool's), nothing in common; base: its snapshot is here, the one it
# builds on and the bookmark are gone; full: alone, and the copy there is too big for a second one
broken() {
    local c i n e=$ENG d=$DOOR ds=$RP/$ID/share-docs
    for c in ${*:-here renamed gone alone moved base full}; do
        teardown >/dev/null 2>&1; setup >/dev/null || exit 1; pairs 1 >/dev/null; clock "2027-01-01 03:00"
        ENG=old DOOR=old; head -c "$([[ $c == full ]] && echo 550000000 || echo 200000000)" /dev/urandom > $L/mnt/maple/docs/k.bin; run b0 >/dev/null; day; run b1 >/dev/null; day
        head -c 350000000 /dev/urandom > $L/mnt/maple/docs/big.bin; echo "share:docs 300000000" > $L/door.cut; run cut >/dev/null; day; ENG=$e DOOR=$d
        say "$c ($ENG/$DOOR): receiver [$(rsn docs)] used $(zfs get -Hp -o value used "$RP/$ID"), token $(zfs get -H -o value receive_resume_token "$ds" | cut -c1-12), sender [$(ssn docs)]"
        n=$(last "$(ssn docs)"); rm -f $L/mnt/maple/docs/big.bin
        case $c in
            renamed) zfs rename "$SP/maple/docs@uso-backup-$n" "$SP/maple/docs@by-hand" ;;
            gone) sdel docs "$n" ;;
            alone|moved|full) zfs destroy "$SP/maple/docs#uso-partner-$ID"; sdel docs $(ssn docs) >/dev/null; [[ $c == moved ]] && zfs rename "$SP/maple" "$SP/oak" ;;
            base) zfs destroy "$SP/maple/docs#uso-partner-$ID"; for i in $(ssn docs); do [[ $i == "$n" ]] || sdel docs "$i"; done ;;
        esac
        for i in 1 2; do run n$i | dg | cut -c1-300; grep -E 'interrupted transfer' "$DATA/logs/latest.log" | sed 's/^/   log: /' | cut -c1-200; day; done
        echo "   token now: $(zfs get -H -o value receive_resume_token "$ds" | cut -c1-12)"; finds; doorlog; teardown >/dev/null
    done
}
# a VM's dataset as the copy (unit vm:labvm: a vdisk file in a dataset of its own, changed in place), sent by hand
# through the door - the door and her deletion are the same code for every unit. (A zvol is no unit: the door's first
# receive sets mountpoint=legacy, which zfs refuses for a volume - tried 2026-12-14.)
vol() {
    local v=$SP/labvm ds=$RP/$ID/vm-labvm i d
    ENG=new DOOR=new; fresh; echo "$SRC" > $L/door.src
    zfs create -o mountpoint=$L/mnt/labvm "$v" || exit 1
    truncate -s 64M $L/mnt/labvm/vdisk1.img
    for i in 1 2 3 4; do dd if=/dev/urandom of=$L/mnt/labvm/vdisk1.img bs=1M count=2 seek=$((i * 3)) conv=notrunc 2>/dev/null; sync; zfs snapshot "$v@uso-backup-2027020$i-0300"; done
    snd() { zfs send -L -c ${2:+-i "@uso-backup-$2"} "$v@uso-backup-$1" | $L/bin/ssh x "recv vm:labvm uso-backup-$1${2:+ uso-backup-$2}" 2>&1 | tr '\n' ' ' | sed 's/^/   door: /'; echo; }
    snd 20270201-0300; snd 20270202-0300 20270201-0300; snd 20270203-0300 20270202-0300
    echo "   the copy: readonly=$(zfs get -H -o value readonly "$ds") [$(zfs list -H -t snapshot -o name -d1 "$ds" | sed 's/.*@uso-backup-//' | paste -sd' ')]"
    her delete "$ds@uso-backup-20270203-0300" true; echo "   beyond its most recent snapshot now: $(zfs get -Hp -o value written "$ds") bytes"
    snd 20270204-0300 20270202-0300
    d=$L/m; mkdir -p $d; /bin/mount -t zfs -o ro "$ds@uso-backup-20270204-0300" $d
    echo "   the copy: [$(zfs list -H -t snapshot -o name -d1 "$ds" | sed 's/.*@uso-backup-//' | paste -sd' ')] the vdisk as at the sender: $(cmp -s $d/vdisk1.img $L/mnt/labvm/vdisk1.img && echo yes || echo NO)"
    /bin/umount $d
    doorlog; teardown
}
# two partners on one dataset: each its own bookmark, its own copy
two() {
    local a n
    ENG=new DOOR=new; teardown >/dev/null 2>&1; setup >/dev/null || exit 1; settings "7 4 6" two; clock "2027-01-01 03:00"
    for a in 1 2 3; do run b$a | dg; day; done
    echo "   bookmarks: $(zfs list -H -t bookmark -o name -d1 "$SP/maple/docs" | paste -sd' ')"
    say "labattic away for one run: the two build on different snapshots"
    touch $L/door.down.$ID2; run atticdown | dg; rm -f $L/door.down.$ID2; day
    jq -c 'map_values(.["share:docs"].snap)' "$DATA/state/partner-sent.json" | sed 's/^/   partner-sent: /'
    for n in $(jq -r '.[]["share:docs"].snap' "$DATA/state/partner-sent.json"); do her base "$SP/maple/docs@$n"; done
    say "the one labattic builds on deleted at the sender (with the note), then labvault's - a run"
    for n in $(jq -r '.[]["share:docs"].snap' "$DATA/state/partner-sent.json" | sort); do her delete "$SP/maple/docs@$n"; her delete "$SP/maple/docs@$n" true; done
    run after | dg; day
    say "her «Delete» of the newest of labvault's copy: labattic's copy and its transfer untouched"
    hdel docs "$(last "$(rsn docs)")"; run after2 | dg
    echo "   labvault [$(rsn docs)]"; echo "   labattic [$(zfs list -H -t snapshot -o name -s createtxg -d 1 "$RP/$ID2/share-docs" | sed 's/.*@uso-backup-//' | paste -sd' ')]"
    doorlog; teardown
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
case "$cmd" in setup|run|show|teardown|door|as_office|settings|clock|day|matrix|rsn|ssn|rdel|sdel|hdel|asides|her|hers|more|gate|quota|room|sizes|broken|vol|two|doorlog|pairs) "$cmd" "$@" ;; *) echo "setup | run [label] | show | door <words> | as_office <php> | settings <ret> | clock <when> | day [n] | matrix | hers | more | gate | quota | room | sizes | broken | vol | two | teardown   (ENG=old|was|new DOOR=old|was|new)"; exit 2 ;; esac

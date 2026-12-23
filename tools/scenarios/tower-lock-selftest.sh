#!/bin/bash
# The lock around a server (tower-lock.sh, run.sh) without a server: `bash tools/scenarios/tower-lock.sh --self-test`.
# ssh, rsync and sleep are stand-ins in a folder of their own; HOME and the lock lie there too. What must hold: nothing goes
# to a server someone else holds, and code is installed only under its scenario lock. Exit 0 all of it, 1 something not.
set -u
here=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
t=$(mktemp -d "${TMPDIR:-/tmp}/uso-lock-st.XXXXXX") || exit 2
trap '[[ $t == */uso-lock-st.* ]] && rm -rf -- "$t"' EXIT
mkdir -p "$t/bin" "$t/home"
cat > "$t/bin/ssh" <<'S'
#!/bin/bash
cmd=${*: -1}
case $cmd in
    *'ip -4 -o addr'*) echo 192.168.7.111 ;;
    *'ps -eo pid=,etime=,args='*) echo "ask-busy" >>"$ST/log"; cat "$ST/busy" 2>/dev/null ;;
    *dev-sync.sh*) echo "dev-sync: $cmd" >>"$ST/log"; exit "$(cat "$ST/devsync-rc" 2>/dev/null || echo 0)" ;;
    *'--list'*) echo "list" >>"$ST/log" ;;               # none: run.sh ends there
    *) cat >/dev/null 2>&1 </dev/null; echo "other" >>"$ST/log" ;;
esac
exit 0
S
printf '#!/bin/bash\necho "rsync" >>"$ST/log"\n' > "$t/bin/rsync"
printf '#!/bin/bash\nexit 0\n' > "$t/bin/sleep"
chmod +x "$t/bin/"*
export ST=$t HOME=$t/home PATH="$t/bin:$PATH" USO_TOWER_LOCK=$t/tower.lock
bad=0
is() { if [[ $2 == "$3" ]]; then echo "ok    $1"; else echo "FAIL  $1 — expected «$2», got «$3»"; bad=1; fi; }
go() { : >"$t/log"; bash "$here/run.sh" tower --only x "$@" >"$t/out" 2>&1; rc=$?; }
did() { grep -c "$1" "$t/log"; }
held() { mkdir -p "$t/tower.lock"; printf 'pid=%s\nwhat=%s\nsince=now\n' "$1" "$2" > "$t/tower.lock/owner"; }

go --dev-sync --wait 0
is "free: the code is copied and installed, the run goes on to its list" "2 1 1" "$rc $(did '^dev-sync') $(did '^list')"
is "free: installed only under the server's scenario lock" 1 "$(grep -c 'flock -o -w 0 -E 75 /tmp/uso-scenarios.lock bash .*/plugin/dev-sync.sh' "$t/log")"
is "free: asked for another run before anything was copied" "ask-busy" "$(grep -m1 -E 'ask-busy|rsync|dev-sync' "$t/log")"
is "free: the lock is let go at the end" no "$([[ -e $t/tower.lock ]] && echo yes || echo no)"

/bin/sleep 60 & other=$!
held "$other" "another worker"
go --dev-sync --wait 0
is "held on the Mac: exit 5, nothing copied, nothing installed" "5 0 0" "$rc $(did '^rsync') $(did '^dev-sync')"
is "held on the Mac: says who" 1 "$(grep -c 'not free.*another worker' "$t/out")"
is "held on the Mac: the other's lock stays" "$other" "$(sed -n 's/^pid=//p' "$t/tower.lock/owner")"
kill "$other"; wait "$other" 2>/dev/null
go --dev-sync --wait 0
is "its owner gone: taken over" "2 1" "$rc $(did '^dev-sync')"

echo '4711 01:02 bash /tmp/uso-scenarios/tree-x/tools/scenarios/run-local.sh --one y' > "$t/busy"
go --dev-sync --wait 0
is "a run on the server without the Mac's lock: exit 5, nothing copied, nothing installed" "5 0 0" "$rc $(did '^rsync') $(did '^dev-sync')"
is "…: the Mac's lock is let go" no "$([[ -e $t/tower.lock ]] && echo yes || echo no)"
rm "$t/busy"

echo 75 > "$t/devsync-rc"
go --dev-sync --wait 0
is "the server's scenario lock held: exit 5, no scenario" "5 0" "$rc $(did '^list')"
rm "$t/devsync-rc"

held "$$" "prerelease"
go --dev-sync --wait 0
is "called by the holder (prerelease.sh, nightly.sh): goes on under its lock and leaves it" "2 1 $$" "$rc $(did '^dev-sync') $(sed -n 's/^pid=//p' "$t/tower.lock/owner")"
((bad)) && exit 1
echo "tower-lock: all held"

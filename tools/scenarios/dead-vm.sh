#!/bin/bash
# The VM of the release test «server dead» that boots (README.md, «Server dead»): UEFI, a TPM, and three things it must still know on
# the new server - a file on its disk, an EFI variable (NVRAM) and a value in its TPM. Runs on the test servers, as root.
#
#   dead-vm.sh fetch      once, on the old server: Alpine's own UEFI image, checked against the sum pinned here AND the one on Alpine's site
#   dead-vm.sh build      once, on the old server: the guest agent and the TPM tools into it (a throw-away VM, libvirt's network)
#   dead-vm.sh ready      is the built disk there?
#   dead-vm.sh make       the VM for one run, with three new random values written from inside; off again. Prints what is expected, as JSON
#   dead-vm.sh values     boots it and prints what it says now: boot, uuid, mac, token, efi, tpm, one a line by a tab; off again
#   dead-vm.sh undo       the VM, its NVRAM, its TPM and its disk are gone
#
# virsh is called for two names only, $VMX and $BUILD (v() refuses any other), never for a VM that was there before.
# The image: «metal», because the kernel of Alpine's smaller cloud image has no TPM driver (its config, 3.22: no CONFIG_TCG_*).
# Exit: 0 done, 1 failed, 2 refused.
set -u
PATH=/usr/local/sbin:/usr/sbin:/sbin:/usr/local/bin:/usr/bin:/bin
. "$(dirname "${BASH_SOURCE[0]}")/dead-probe.sh"
readonly BUILD=uso-dead-build
readonly DIR=/mnt/user/domains/uso-dead-vm
readonly REL=3.22.4
readonly IMG=nocloud_alpine-$REL-x86_64-uefi-cloudinit-metal-r0.qcow2
readonly URL=https://dl-cdn.alpinelinux.org/alpine/v${REL%.*}/releases/cloud
readonly SUM=f36d4829722ed90b726e85a36bbe759a915e4ff5c4276add2181fcbba4509877edfbff198b0828d36b3aa24a29a7d8d2435548b42c9dfdbc9926ad2ce189bb7d
readonly OVMF=/usr/share/qemu/ovmf-x64
readonly QEMU=/etc/libvirt/qemu
readonly EFIVAR=UsoDead-7d1f0f6a-3c55-4a2b-9c1e-75736f646561
readonly NV=0x1500016
CFG=/boot/config/plugins/unraid-secretary-office/unraid-secretary-office.cfg

say() { printf '%s %s\n' "$(date +%T)" "$*" >&2; }
v() {               # <verb> <name> …: virsh, for this test's own two names only
    case ${2:-} in "$VMX"|"$BUILD") timeout 60 virsh "$@" < /dev/null ;; *) say "refused: virsh $1 ${2:-}"; return 2 ;; esac
}
state() { v domstate "$1" 2>/dev/null | head -1; }              # empty: there is no such VM
wait_state() { local n=$3; while ((n-- > 0)); do [[ $(state "$1") == "$2" ]] && return 0; sleep 2; done; return 1; }     # <name> <state> <tries>
service() { pidof libvirtd >/dev/null && timeout 20 virsh version >/dev/null 2>&1 || { say "the VM service does not run"; return 2; }; }
cache() {           # where the image lies between the runs: beside the office's data folder, as the other test disks
    local d; d=$(sed -n 's/^DATA_DIR="\{0,1\}\([^"]*\)"\{0,1\}$/\1/p' "$CFG" 2>/dev/null | tail -1)
    [[ $d == /mnt/*/* && $d != *..* ]] || { say "no data folder in $CFG"; return 2; }
    echo "$(dirname "${d%/}")/scenarios-cache/iso"
}
memory() { local m; m=$(awk '/^MemAvailable/ { print int($2 / 1024) }' /proc/meminfo); ((m >= ${1:-700})) || { say "only $m MB of memory available"; return 2; }; }

fetch() {
    local c s; c=$(cache) || return 2; mkdir -p "$c" || return 1
    [[ -s $c/$IMG ]] && echo "$SUM  $c/$IMG" | sha512sum -c --status && { say "there already: $c/$IMG"; return 0; }
    s=$(curl -fsS -m 60 "$URL/$IMG.sha512" | tr -d '[:space:]' | cut -c1-128); [[ $s == "$SUM" ]] || { say "the sum on Alpine's site is not the one pinned here: nothing is fetched"; return 1; }
    say "fetching $IMG (about 370 MB)"
    curl -fsS --retry 3 -o "$c/$IMG.part" "$URL/$IMG" && echo "$SUM  $c/$IMG.part" | sha512sum -c --status || { rm -f "${c:?}/${IMG:?}.part"; say "not fetched, or its sum is wrong: deleted"; return 1; }
    mv "$c/$IMG.part" "$c/$IMG" && say "kept: $c/$IMG"
}

# xml <name> <uuid> <mac> <disk> <format> [<seed>]  -> as Unraid's «Add VM» writes a Linux VM with UEFI and TPM
xml() {
    cat << END
<domain type='kvm'>
  <name>$1</name>
  <uuid>$2</uuid>
  <metadata>
    <vmtemplate xmlns="http://unraid" name="Linux" icon="linux.png" os="linux" storage="default"/>
  </metadata>
  <memory unit='MiB'>512</memory>
  <vcpu>1</vcpu>
  <os>
    <type arch='x86_64' machine='q35'>hvm</type>
    <loader readonly='yes' type='pflash'>$OVMF/OVMF_CODE-pure-efi-tpm.fd</loader>
    <nvram>$QEMU/nvram/$2_VARS-pure-efi-tpm.fd</nvram>
    <boot dev='hd'/>
  </os>
  <features><acpi/><apic/></features>
  <cpu mode='host-passthrough'/>
  <clock offset='utc'/>
  <on_poweroff>destroy</on_poweroff>
  <devices>
    <emulator>/usr/bin/qemu-system-x86_64</emulator>
    <disk type='file' device='disk'><driver name='qemu' type='$5' cache='writeback'/><source file='$4'/><target dev='vda' bus='virtio'/></disk>
$([[ -n ${6:-} ]] && echo "    <disk type='file' device='disk'><driver name='qemu' type='raw'/><source file='$6'/><target dev='vdb' bus='virtio'/><readonly/></disk>")
    <interface type='network'><mac address='$3'/><source network='default'/><model type='virtio'/></interface>
    <serial type='pty'><target port='0'/></serial>
    <channel type='unix'><target type='virtio' name='org.qemu.guest_agent.0'/></channel>
    <tpm model='tpm-tis'><backend type='emulator' version='2.0' persistent_state='yes'/></tpm>
  </devices>
</domain>
END
}
define() {          # <name> <uuid> <mac> <disk> <format> [<seed>]
    local rc
    case $1 in "$VMX"|"$BUILD") ;; *) say "refused: $1"; return 2 ;; esac
    [[ -z $(state "$1") ]] || { say "a VM $1 is there already"; return 2; }
    mkdir -p "$QEMU/nvram" && cp "$OVMF/OVMF_VARS-pure-efi-tpm.fd" "$QEMU/nvram/$2_VARS-pure-efi-tpm.fd" && xml "$@" > "/tmp/$1.xml" && timeout 60 virsh define "/tmp/$1.xml" >/dev/null 2>&1 < /dev/null; rc=$?
    rm -f "/tmp/${1:?}.xml"; ((rc == 0)) || { say "libvirt does not take $1"; return 1; }
}
gone() {            # <name>: with its NVRAM and its TPM. Never a disk
    local u; [[ -n $(state "$1") ]] || return 0
    u=$(v domuuid "$1" 2>/dev/null | head -1)
    [[ $(state "$1") == 'shut off' ]] || { v shutdown "$1" --mode agent >/dev/null 2>&1; wait_state "$1" 'shut off' 20 || { v destroy "$1" >/dev/null 2>&1; wait_state "$1" 'shut off' 10; }; }
    v undefine "$1" --nvram --tpm >/dev/null 2>&1 || v undefine "$1" --nvram >/dev/null 2>&1 || { say "$1 does not go"; return 1; }
    [[ $u =~ ^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$ ]] && rm -rf "${QEMU:?}/swtpm/tpm-states/${u:?}" "${QEMU:?}/nvram/${u:?}_VARS-pure-efi-tpm.fd"
    return 0
}
answers() { local i; for ((i = 0; i < ${2:-90}; i++)); do v qemu-agent-command "$1" '{"execute":"guest-ping"}' >/dev/null 2>&1 && return 0; sleep 2; done; return 1; }
inside() {          # <name> <script>  -> what it prints; its exit code. Through the guest agent
    local p o i
    p=$(v qemu-agent-command "$1" "$(jq -cn --arg s "$2" '{execute: "guest-exec", arguments: {path: "/bin/sh", arg: ["-c", $s], "capture-output": true}}')" 2>/dev/null | jq -r '.return.pid // empty')
    [[ $p =~ ^[0-9]+$ ]] || { say "$1: the guest agent starts nothing"; return 1; }
    for ((i = 0; i < 60; i++)); do
        o=$(v qemu-agent-command "$1" "{\"execute\":\"guest-exec-status\",\"arguments\":{\"pid\":$p}}" 2>/dev/null)
        [[ $(jq -r '.return.exited' <<< "$o" 2>/dev/null) == true ]] && { jq -r '.return."out-data" // "" | @base64d' <<< "$o"; return "$(jq -r '.return.exitcode // 1' <<< "$o")"; }
        sleep 1
    done
    return 1
}
readonly PREPARE='modprobe -q tpm_tis; modprobe -q tpm_crb; d=/sys/firmware/efi/efivars; ls $d 2>/dev/null | grep -q . || { modprobe -q efivarfs; mount -t efivarfs efivarfs $d; }'
put() {             # <name> <token> <efi> <tpm>: three times 32 signs, written from inside
    inside "$1" "$PREPARE; printf %s $2 > /root/uso-dead-token && printf '\\007\\000\\000\\000%s' $3 > \$d/$EFIVAR \
        && { tpm2_nvundefine -C o $NV >/dev/null 2>&1; tpm2_nvdefine $NV -C o -s 32 -a 'ownerread|ownerwrite' >/dev/null 2>&1 && printf %s $4 | tpm2_nvwrite $NV -C o -i - >/dev/null 2>&1; } && sync" >/dev/null
}
get() { inside "$1" "$PREPARE; printf 'token\\t%s\\n' \"\$(cat /root/uso-dead-token 2>/dev/null)\"; printf 'efi\\t%s\\n' \"\$(tail -c +5 \$d/$EFIVAR 2>/dev/null)\"; printf 'tpm\\t%s\\n' \"\$(tpm2_nvread $NV -C o -s 32 2>/dev/null)\"; true"; }
off() { v shutdown "$1" --mode agent >/dev/null 2>&1; wait_state "$1" 'shut off' 60 || { say "$1 does not shut down"; return 1; }; }

build() {
    local c w u rc=1 a b t; c=$(cache) || return 2
    service && memory 800 && [[ -s $c/$IMG ]] || { say "fetch first, or no room"; return 2; }
    timeout 20 virsh net-info default 2>/dev/null | grep -q '^Active: *yes' || { say "libvirt's network «default» is not active"; return 2; }
    [[ -z $(state "$BUILD") ]] || { say "$BUILD is left over: undo first"; return 2; }
    w=$(mktemp -d "$c/.dead-build.XXXXXX") && u=$(cat /proc/sys/kernel/random/uuid) || return 1
    build_in "$c" "$w" "$u"; rc=$?
    gone "$BUILD"; [[ $w == */.dead-build.* ]] && rm -rf "${w:?}"
    return $rc
}
build_in() {        # <cache> <work folder> <uuid>
    local c=$1 w=$2 u=$3 a b t
    qemu-img convert -O qcow2 "$c/$IMG" "$w/disk.qcow2" && qemu-img resize -q "$w/disk.qcow2" +300M || return 1
    printf '%s\n' '#cloud-config' 'hostname: uso-dead-vm' 'ssh_pwauth: false' 'package_update: true' 'packages: [qemu-guest-agent, tpm2-tools, tpm2-tss-tcti-device]' 'runcmd:' '  - rc-update add qemu-guest-agent default' \
        '  - touch /etc/cloud/cloud-init.disabled' '  - sync' 'power_state: {mode: poweroff, delay: now, timeout: 30}' > "$w/user-data"
    printf 'instance-id: uso-dead-build\nlocal-hostname: uso-dead-vm\n' > "$w/meta-data"
    truncate -s 4M "$w/seed.img" && mkfs.vfat -n CIDATA "$w/seed.img" >/dev/null && mcopy -i "$w/seed.img" "$w/user-data" "$w/meta-data" :: || return 1
    say "first boot: the guest agent and the TPM tools are installed (some minutes)"
    define "$BUILD" "$u" "$(mac)" "$w/disk.qcow2" qcow2 "$w/seed.img" && v start "$BUILD" >/dev/null && wait_state "$BUILD" 'shut off' 300 || { say "it did not switch itself off"; return 1; }
    gone "$BUILD" || return 1
    say "second boot: it must answer and keep the three values over a restart"
    a=$(rnd) b=$(rnd) t=$(rnd)
    define "$BUILD" "$u" "$(mac)" "$w/disk.qcow2" qcow2 && v start "$BUILD" >/dev/null && answers "$BUILD" && put "$BUILD" "$a" "$b" "$t" && off "$BUILD" && v start "$BUILD" >/dev/null && answers "$BUILD" || { say "no agent, or the values were not written"; return 1; }
    [[ $(get "$BUILD") == "$(printf 'token\t%s\nefi\t%s\ntpm\t%s' "$a" "$b" "$t")" ]] || { say "it does not know them after a restart: $(get "$BUILD" | cut -c1-12 | tr '\n' ' ')"; return 1; }
    inside "$BUILD" 'rm -f /root/uso-dead-token; sync' >/dev/null
    off "$BUILD" && mv "$w/disk.qcow2" "$c/alpine-dead.qcow2" && say "kept: $c/alpine-dead.qcow2"
}
rnd() { openssl rand -hex 16; }
mac() { printf '52:54:00:%s' "$(openssl rand -hex 3 | sed 's/../&:/g; s/:$//')"; }
ready() { local c; c=$(cache) && [[ -s $c/alpine-dead.qcow2 ]]; }

make() {
    local c u m a b t; c=$(cache) || return 2
    service && memory 700 && ready || { say "no VM service, no memory, or no built disk"; return 2; }
    [[ -z $(state "$VMX") && ! -e $DIR ]] || { say "$VMX or its folder is left over"; return 2; }
    u=$(cat /proc/sys/kernel/random/uuid) m=$(mac) a=$(rnd) b=$(rnd) t=$(rnd)
    mkdir "$DIR" && qemu-img convert -O raw "$c/alpine-dead.qcow2" "$DIR/vdisk1.img" || return 1
    define "$VMX" "$u" "$m" "$DIR/vdisk1.img" raw && v start "$VMX" >/dev/null && answers "$VMX" && put "$VMX" "$a" "$b" "$t" && off "$VMX" || { say "the VM was not made"; return 1; }
    jq -n --arg u "$u" --arg m "$m" --arg a "$a" --arg b "$b" --arg t "$t" '{kind: "vm", via: "own", values: {boot: "yes", uuid: $u, mac: $m, token: $a, efi: $b, tpm: $t}}'
}
values() {
    local o
    service || return 2
    [[ -n $(state "$VMX") ]] || { printf 'boot\tno such VM\n'; return 0; }
    printf 'uuid\t%s\n' "$(v domuuid "$VMX" 2>/dev/null | head -1)"; printf 'mac\t%s\n' "$(v domiflist "$VMX" 2>/dev/null | grep -oE '([0-9a-f]{2}:){5}[0-9a-f]{2}' | head -1)"
    o=$(v start "$VMX" 2>&1 >/dev/null) || { printf 'boot\tit does not start: %s\n' "$(tr '\t\n' '  ' <<< "$o" | cut -c1-300)"; return 0; }
    answers "$VMX" 120 || { printf 'boot\tit starts, but nothing answers inside within 4 minutes\n'; return 0; }
    printf 'boot\tyes\n'; get "$VMX"; off "$VMX"
}
undo() {
    local rc=0
    if pidof libvirtd >/dev/null; then gone "$VMX" || rc=1; gone "$BUILD" || rc=1; elif [[ -e $DIR ]]; then say "the VM service is off: the VM itself can not be looked at"; rc=1; fi
    ((rc == 0)) && [[ -e $DIR ]] && { rm -f "${DIR:?}/vdisk1.img"; rm -rf "${DIR:?}/.uso-backup"; rmdir "$DIR" || rc=1; }
    return $rc
}

case ${1:-} in
    fetch|build|ready|make|values|undo) "$1" ;;
    self) "${@:2}" ;;                                   # the self-test: one function
    *) awk 'NR > 1 { if (!/^#/) exit; sub(/^# ?/, ""); print }' "$0"; exit 2 ;;
esac

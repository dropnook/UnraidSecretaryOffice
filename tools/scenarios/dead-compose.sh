#!/bin/bash
# «docker compose» for the release test «server dead» (README.md, «Server dead»): neither test server has it, a user with a stack does.
#   dead-compose.sh <folder>     on the Mac: the official binary (GitHub release of docker/compose) into <folder>/docker-compose. Its
#                                checksum must be the one below and the one published beside it. Exit 2: not there, not the right one
# dead.sh sends it to both servers into the test's own folder; it goes with that folder.
set -u
V=v5.8.1 F=docker-compose-linux-x86_64
SUM=cf2713394ca63900da5d00e0be12045634cea93a504e1ab2f2ae24eed7f2d359
URL=https://github.com/docker/compose/releases/download/$V
d=${1:?a folder}; f=$d/docker-compose
no() { rm -f "${f:?}.part"; echo "docker compose $V: $*"; exit 2; }
[[ -d $d ]] || no "no folder $d"
p=$(curl -fsSL -m 60 "$URL/$F.sha256") || no 'its published checksum did not come'
p=${p%% *}
[[ $p == "$SUM" ]] || no "the published checksum is another one than this test knows ($p)"
curl -fsSL -m 600 -o "$f.part" "$URL/$F" || no 'it did not come'
s=$(shasum -a 256 < "$f.part") || no 'no checksum could be made'
[[ ${s%% *} == "$SUM" ]] || no 'what came has the wrong checksum'
chmod 755 "$f.part" && mv "$f.part" "$f" || no "$f was not written"
echo "docker compose $V, checksum as published"

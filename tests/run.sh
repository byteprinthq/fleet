#!/usr/bin/env bash
# run.sh <panel> [part ...]: every test of Fleet on a test panel with the extension installed. Parts: work ends move break tell many (tell needs News).
# It makes two pretended nodes, servers and people of its own and takes away only those. Never point it at a panel people use.
set -u; cd "$(dirname "$0")"; export MSYS_NO_PATHCONV=1
panel=${1:?which panel, e.g. byteprint-all}; shift; box=${panel%-panel-1}-panel-1
parts=${*:-work ends move break tell many}
dir=/tmp/fleet-run$$-$RANDOM
bad=0
docker exec "$box" php -v >/dev/null 2>&1 || { echo "setup: the panel $box does not answer"; exit 1; }
docker exec "$box" test -d /app/extensions/fleet || { echo "setup: Fleet is not installed on $panel"; exit 1; }
tidy() { docker exec "$box" rm -rf "$dir"; }
trap 'tidy; exit 143' INT TERM HUP
docker exec "$box" mkdir -p "$dir" && tar -C .. -cf - php tests | docker exec -i "$box" tar -C "$dir" -xmf - 2>/dev/null || { echo "setup: the files could not be copied"; tidy; exit 1; }
for part in $parts; do
    [ -f "$part.php" ] || { echo "$part: there is no such part"; bad=1; continue; }
    out=$(docker exec -w "$dir" "$box" timeout 600 php "tests/$part.php" 2>&1); code=$?
    end=$(echo "$out" | grep -E '^[0-9]+ asked, [0-9]+ wrong$' | tail -n 1)
    if [ $code = 0 ] && [ "${end#*, }" = "0 wrong" ]; then echo "$part: ${end%% *} right"
    else echo "$part: WRONG, ${end:-did not run to the end (code $code)}"; echo "$out" | grep '^WRONG' | head -n 20; [ -n "$end" ] || echo "$out" | tail -n 12; bad=1; fi
    echo "$out" | grep -E ' ms$| MB$| min$|not tried' | sed "s/^/  /"
done
tidy
exit $bad

#!/usr/bin/env bash
# TC-002 (Workbench-Vorhaben 044): Namen je Clone. Ohne Container: liest die Namen aus dem Makefile zweier Kopien des Kits
# in verschiedenen Verzeichnissen.
set -euo pipefail

kit=php-service-kit
namen_vars=(DEV_IMAGE DEV_CONTAINER BROKER BROKER_NETWORK BUILDER SETUP_IMAGE)    # was make anlegt: je Clone eigene Namen
cache_var="COMPOSER_VOLUME"     # Paket-Cache: je Kit geteilt (leer: keiner)
aussen=(DEV_CONTAINER BUILDER SETUP_IMAGE)        # beim Aufruf gesetzt: gilt unverändert

repo="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd -P)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
fehler=0
fail() { echo "FEHLER: $*" >&2; fehler=1; }
kennung() { printf %s "$1" | sha256sum | cut -c1-8; }

# namen <verzeichnis> <variable…> [-- <zuweisung…>] — die Werte der Variablen, wie make sie dort auflöst
namen() {
    local dir="$1" ausgabe="" v
    shift
    local vars=() args=()
    while [ $# -gt 0 ] && [ "$1" != "--" ]; do vars+=("$1"); shift; done
    [ $# -eq 0 ] || { shift; args=("$@"); }
    for v in "${vars[@]}"; do ausgabe+=" \$($v)"; done
    (cd "$dir" && make -s --no-print-directory "${args[@]}" --eval "namen: ; @echo$ausgabe" namen)
}

# given: zwei Kopien des Kits in zwei Verzeichnissen A und B
for k in a b; do
    mkdir "$work/$k"
    cp "$repo/Makefile" "$work/$k/"
done
dir_a="$(cd "$work/a" && pwd -P)"
dir_b="$(cd "$work/b" && pwd -P)"

# when: die Namen werden aus den Kopien gelesen
read -r -a namen_a <<<"$(namen "$dir_a" "${namen_vars[@]}")"
read -r -a namen_b <<<"$(namen "$dir_b" "${namen_vars[@]}")"
kennung_a="$(kennung "$dir_a")"
kennung_b="$(kennung "$dir_b")"

# then: A und B — jeder Name beginnt mit dem Kit-Namen und enthält die Kennung seines Verzeichnisses, keiner gemeinsam
[ "${#namen_a[@]}" -eq "${#namen_vars[@]}" ] || fail "A: ${#namen_vars[@]} Namen erwartet, gelesen: ${namen_a[*]}"
[ "$kennung_a" != "$kennung_b" ] || fail "Kennungen von A und B gleich"
for n in "${namen_a[@]}"; do
    case "$n" in "$kit-$kennung_a"*) ;; *) fail "A: '$n' beginnt nicht mit $kit-$kennung_a" ;; esac
done
for n in "${namen_b[@]}"; do
    case "$n" in "$kit-$kennung_b"*) ;; *) fail "B: '$n' beginnt nicht mit $kit-$kennung_b" ;; esac
    for a in "${namen_a[@]}"; do [ "$n" != "$a" ] || fail "Name '$n' in A und B gemeinsam"; done
done

# then: Werte beim Aufruf bleiben unverändert (Wächter)
zuweisungen=()
for v in "${aussen[@]}"; do zuweisungen+=("$v=x-$v"); done
read -r -a namen_x <<<"$(namen "$dir_a" "${aussen[@]}" -- "${zuweisungen[@]}")"
for i in "${!aussen[@]}"; do
    [ "${namen_x[$i]}" = "x-${aussen[$i]}" ] || fail "${aussen[$i]}=x-${aussen[$i]} überschrieben: ${namen_x[$i]}"
done

# then: der Paket-Cache ist in A und B derselbe (Wächter)
if [ -n "$cache_var" ]; then
    [ "$(namen "$dir_a" "$cache_var")" = "$(namen "$dir_b" "$cache_var")" ] || fail "$cache_var in A und B verschieden"
fi

if [ "$fehler" -eq 0 ]; then echo "clone-namen: ok"; fi
exit "$fehler"

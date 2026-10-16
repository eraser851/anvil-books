#!/usr/bin/env bash
# scan-forbidden.sh - forbidden-content scan (bash: Git Bash on Windows, Linux).
#
# Checks every file that git would commit or could add (git ls-files --cached
# --others --exclude-standard, run from the repository root) for:
#   1. forbidden file names (env files, key files, SQLite files, backups);
#   2. forbidden content (private key blocks and common API token formats);
#   3. private terms from a denylist that lives OUTSIDE the repository.
# Terms from the denylist are never printed: a match is reported as
# "path:line: denylist entry #N". If a term appears in a file PATH, the matched
# part of the path is shown as *** so that logs never leak it.
#
# Usage:   bash scripts/scan-forbidden.sh [options]
# Options: --require-denylist   a missing denylist is an error (exit 2)
#          --include-ignored    also check the NAMES of git-ignored files on
#                               disk (ignored folders are not entered)
#          -h, --help
# Denylist: env ANVIL_DENYLIST, else <repo root>/../.private/denylist.txt
# Exit codes: 0 clean, 1 findings, 2 usage or setup error.
# Needs: bash 4.4+, git, GNU grep (with -P for "re:" denylist lines), xargs, stat, sort.
# See scripts/README.md for the full description. Behaves like scan-forbidden.ps1.
#
# SELF-EXCLUSION: the secret patterns below are written out in the two scan
# scripts (scripts/scan-forbidden.ps1 and .sh), and a sample added to a comment
# there would match them. Those two files are therefore excluded from the
# content-pattern check ONLY. They are still checked against the denylist and
# by file name.

set -u
export LC_ALL=C   # byte-wise string handling inside this script

MAX_CONTENT_BYTES=$((5 * 1024 * 1024))
BINARY_PROBE_BYTES=8192
SELF_EXCLUDED=("scripts/scan-forbidden.ps1" "scripts/scan-forbidden.sh")

# Content patterns (case-sensitive, grep -E): label and pattern, same index.
SECRET_LABELS=("private key block" "AWS access key id" "live payment key" "Anthropic API key" "API secret key" "GitHub token" "Slack token")
SECRET_PATTERNS=(
    '-----BEGIN ([A-Z0-9]+ )*PRIVATE KEY'
    'AKIA[0-9A-Z]{16}'
    '(sk|rk)_live_[A-Za-z0-9]{10,}'
    'sk-ant-[A-Za-z0-9_-]{10,}'
    'sk-[A-Za-z0-9]{32,}'
    'ghp_[A-Za-z0-9]{36}'
    'xox[baprs]-[A-Za-z0-9-]{8,}'
)

usage() {
    echo "Usage: scan-forbidden.sh [--require-denylist] [--include-ignored] [-h|--help]"
    echo "  --require-denylist  treat a missing private denylist as an error (exit 2)"
    echo "  --include-ignored   also check the names of git-ignored files on disk"
    echo "Denylist path: env ANVIL_DENYLIST, else <repo root>/../.private/denylist.txt"
    echo "Exit codes: 0 clean, 1 findings, 2 usage or setup error."
}

die() {
    echo "ERROR: $*" >&2
    exit 2
}

note() {
    printf 'NOTE: %s\n' "$*"
}

declare -A shown   # real path -> path as it may be printed (denylist matches masked)
show_path() {
    printf '%s' "${shown[$1]-$1}"
}

findings=()   # records: path TAB line TAB message
add_finding() {
    local rec
    printf -v rec '%s\t%s\t%s' "${shown[$1]-$1}" "$2" "$3"
    findings+=("$rec")
}

# ---- arguments ----
require_denylist=0
include_ignored=0
for arg in "$@"; do
    case "$arg" in
        --require-denylist) require_denylist=1 ;;
        --include-ignored) include_ignored=1 ;;
        -h|--help) usage; exit 0 ;;
        *) echo "ERROR: unknown argument: $arg" >&2; usage >&2; exit 2 ;;
    esac
done

# ---- repository root and git ----
script_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd) || die "cannot find the script folder"
root=$(cd "$script_dir/.." && pwd) || die "cannot find the repository root"
cd "$root" || die "cannot enter $root"
command -v git >/dev/null 2>&1 || die "git was not found on PATH."
[ "$(git rev-parse --is-inside-work-tree 2>/dev/null)" = "true" ] || die "$root is not inside a git work tree."

# ---- grep locale: -P needs a UTF-8 or single-byte locale; Git Bash's "C" is neither ----
grep_locale=""
for l in C.UTF-8 C en_US.UTF-8; do
    if printf 'x\n' | LC_ALL="$l" grep -q -P 'x' 2>/dev/null; then
        grep_locale=$l
        break
    fi
done
have_grep_p=1
if [ -z "$grep_locale" ]; then
    have_grep_p=0
    grep_locale=C
fi

# ---- denylist (outside the repository; terms are never printed) ----
denylist=${ANVIL_DENYLIST:-}
denylist_shown=$denylist
if [ -z "$denylist" ]; then
    denylist="$(cd "$root/.." && pwd)/.private/denylist.txt"
    denylist_shown=$denylist
else
    win_path_re='^[A-Za-z]:[\\/]'
    if [[ $denylist =~ $win_path_re ]] && command -v cygpath >/dev/null 2>&1; then
        denylist=$(cygpath -u "$denylist")
    fi
fi

dl_kind=()   # "lit" or "re"
dl_val=()
if [ -e "$denylist" ]; then
    { [ -f "$denylist" ] && [ -r "$denylist" ]; } || die "cannot read the private denylist at $denylist_shown."
    first=1
    n=0
    while IFS= read -r line || [ -n "$line" ]; do
        line=${line%$'\r'}
        if [ "$first" -eq 1 ]; then
            line=${line#$'\xef\xbb\xbf'}
            first=0
        fi
        line=${line#"${line%%[![:space:]]*}"}
        line=${line%"${line##*[![:space:]]}"}
        [ -z "$line" ] && continue
        case $line in '#'*) continue ;; esac
        n=$((n + 1))
        if [[ $line == re:* ]]; then
            pat=${line#re:}
            [ -n "$pat" ] || die "denylist entry #$n is an empty regular expression."
            [ "$have_grep_p" -eq 1 ] || die "this grep has no -P support, needed for the regular-expression denylist entries."
            LC_ALL="$grep_locale" grep -P -e "$pat" </dev/null >/dev/null 2>&1
            [ $? -le 1 ] || die "denylist entry #$n is not a valid regular expression."
            dl_kind+=(re)
            dl_val+=("$pat")
        else
            dl_kind+=(lit)
            dl_val+=("$line")
        fi
    done < "$denylist"
    if [ "${#dl_val[@]}" -eq 0 ]; then
        [ "$require_denylist" -eq 0 ] || die "the private denylist at $denylist_shown has no entries."
        note "private denylist at $denylist_shown has no entries; private-term check skipped."
    else
        note "private denylist loaded (${#dl_val[@]} entries) from $denylist_shown."
    fi
else
    [ "$require_denylist" -eq 0 ] || die "private denylist not found at $denylist_shown (--require-denylist was given)."
    note "private denylist not found at $denylist_shown; private-term check skipped."
fi

# ---- file list ----
tracked=()
while IFS= read -r -d '' f; do
    tracked+=("$f")
done < <(git ls-files -z --cached --others --exclude-standard | sort -z -u)

ignored_names=()
if [ "$include_ignored" -eq 1 ]; then
    while IFS= read -r -d '' f; do
        case $f in */) continue ;; esac
        ignored_names+=("$f")
    done < <(git ls-files -z --others --ignored --exclude-standard --directory | sort -z -u)
fi

all_paths=("${tracked[@]}" "${ignored_names[@]}")
for f in "${all_paths[@]}"; do
    case $f in *$'\n'*) die "a file name contains a newline; this scan cannot handle it." ;; esac
done

# grep_hits GREP_ARGS... : reads NUL-separated file names on stdin, prints "file<TAB>line"
# for each matching line. The matching text itself is never printed.
grep_hits() {
    local gf lr
    xargs -0 -r env LC_ALL="$grep_locale" grep -a -H -n -Z "$@" -- 2>/dev/null |
        while IFS= read -r -d '' gf && IFS= read -r lr; do
            printf '%s\t%s\n' "$gf" "${lr%%:*}"
        done
}

# ---- names and paths of every listed file ----
# Denylist matches in paths. Masks are worked out first, so that every later line
# that mentions such a path shows the masked form.
if [ "${#dl_val[@]}" -gt 0 ] && [ "${#all_paths[@]}" -gt 0 ]; then
    path_hit_paths=()
    path_hit_entries=()
    for k in "${!dl_val[@]}"; do
        mode=-F
        [ "${dl_kind[$k]}" = re ] && mode=-P
        while IFS=: read -r ln _; do
            p=${all_paths[$((ln - 1))]}
            cur=${shown[$p]-$p}
            while IFS= read -r m; do
                [ -n "$m" ] && cur=${cur//"$m"/***}
            done < <(printf '%s\n' "$p" | LC_ALL="$grep_locale" grep -o -i "$mode" -e "${dl_val[$k]}")
            shown[$p]=$cur
            path_hit_paths+=("$p")
            path_hit_entries+=("$((k + 1))")
        done < <(printf '%s\n' "${all_paths[@]}" | LC_ALL="$grep_locale" grep -n -i "$mode" -e "${dl_val[$k]}")
    done
    for i in "${!path_hit_paths[@]}"; do
        add_finding "${path_hit_paths[$i]}" 0 "denylist entry #${path_hit_entries[$i]} (path)"
    done
fi

# Forbidden file names (last path segment, case-insensitive).
for rel in "${all_paths[@]}"; do
    leaf=${rel##*/}
    lc=${leaf,,}
    case $lc in
        .env.example) ;;
        .env|.env.*) add_finding "$rel" 0 "forbidden file name" ;;
        *.pem|*.key|*.p12|*.pfx|id_rsa*|id_ed25519*|*.sqlite|*.bak) add_finding "$rel" 0 "forbidden file name" ;;
    esac
done

# ---- contents of tracked and untracked files ----
existing=()
for f in "${tracked[@]}"; do
    if [ -f "$f" ]; then
        existing+=("$f")
    else
        note "skipped content of missing or non-file entry: $(show_path "$f")"
    fi
done

sizes=()
if [ "${#existing[@]}" -gt 0 ]; then
    while IFS= read -r s; do
        sizes+=("$s")
    done < <(printf '%s\0' "${existing[@]}" | xargs -0 stat -c '%s' -- 2>/dev/null)
    if [ "${#sizes[@]}" -ne "${#existing[@]}" ]; then
        sizes=()
        for f in "${existing[@]}"; do
            s=$(wc -c < "$f" 2>/dev/null) || die "cannot read $(show_path "$f")."
            sizes+=("${s//[[:space:]]/}")
        done
    fi
fi

scan_list=()
for i in "${!existing[@]}"; do
    f=${existing[$i]}
    size=${sizes[$i]}
    if [ "$size" -gt "$MAX_CONTENT_BYTES" ]; then
        note "skipped content of large file (over 5 MB): $(show_path "$f")"
        continue
    fi
    [ "$size" -gt 0 ] || continue
    [ -r "$f" ] || die "cannot read $(show_path "$f")."
    want=$size
    [ "$want" -le "$BINARY_PROBE_BYTES" ] || want=$BINARY_PROBE_BYTES
    chunk=""
    IFS= read -r -d '' -N "$want" chunk < "$f" 2>/dev/null
    # bash drops NUL bytes while reading, so a short chunk means a NUL was present.
    if [ "${#chunk}" -lt "$want" ]; then
        note "skipped content of binary file: $(show_path "$f")"
        continue
    fi
    scan_list+=("$f")
done

if [ "${#scan_list[@]}" -gt 0 ]; then
    pattern_list=()
    for f in "${scan_list[@]}"; do
        skip=0
        for s in "${SELF_EXCLUDED[@]}"; do
            [ "$f" = "$s" ] && skip=1
        done
        [ "$skip" -eq 1 ] || pattern_list+=("$f")
    done

    if [ "${#pattern_list[@]}" -gt 0 ]; then
        for k in "${!SECRET_PATTERNS[@]}"; do
            while IFS=$'\t' read -r hf hl; do
                add_finding "$hf" "$hl" "forbidden content (${SECRET_LABELS[$k]})"
            done < <(printf '%s\0' "${pattern_list[@]}" | grep_hits -E -e "${SECRET_PATTERNS[$k]}")
        done
    fi

    for k in "${!dl_val[@]}"; do
        mode=-F
        [ "${dl_kind[$k]}" = re ] && mode=-P
        while IFS=$'\t' read -r hf hl; do
            add_finding "$hf" "$hl" "denylist entry #$((k + 1))"
        done < <(printf '%s\0' "${scan_list[@]}" | grep_hits -i "$mode" -e "${dl_val[$k]}")
    done
fi

# ---- report ----
count=0
if [ "${#findings[@]}" -gt 0 ]; then
    while IFS=$'\t' read -r p l m; do
        printf '%s:%s: %s\n' "$p" "$l" "$m"
        count=$((count + 1))
    done < <(printf '%s\n' "${findings[@]}" | sort -u -t $'\t' -k1,1 -k2,2n -k3,3)
fi

if [ "$count" -gt 0 ]; then
    echo "FAIL: $count findings."
    exit 1
fi
echo "PASS: no forbidden files or content in ${#all_paths[@]} files."
exit 0

# product.sh - the product's names for the desktop build, from the application's
# product.json (see docs/shared-platform.md, "The product definition"). A library:
# package/package.sh, trial/run-trial.sh and trial/smoke.sh source it and call
# product_load.
#
#   product_load REPO
#
# Sets product_key, product_name, product_id, product_summary, product_data_folder,
# product_port, product_data_noun, product_setup_steps and one product_setup_<step>
# for each of those steps, product_icon_folder, and the menu entry's words
# (product_menu_generic_name, product_menu_categories, product_menu_keywords; see
# product.php), by running product.php (beside this file) with the php
# on PATH. Under Git Bash on Windows the paths are given to PHP in Windows form.
# Returns non-zero, with the reason on standard error, if php is missing or the
# product.json is missing or wrong.

product_load() {
    local repo="$1" here script file vars
    here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
    script="$here/product.php"
    file="$repo/product.json"
    if ! command -v php > /dev/null 2>&1; then
        echo "ERROR: php is needed to read $file." >&2
        return 1
    fi
    if command -v cygpath > /dev/null 2>&1; then
        script="$(cygpath -w "$script")"
        file="$(cygpath -w "$file")"
    fi
    vars="$(php "$script" "$file" | tr -d '\r')" || return 1
    eval "$vars"
}

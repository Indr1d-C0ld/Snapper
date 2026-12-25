# shellcheck shell=bash
# Percorsi di Snapper per gli script di shell, letti da config.php: APPDIR, DATA, ARCH, DB, PHP.
# Da includere con:  . "$(dirname "$(readlink -f "$0")")/percorsi.sh"
# Le variabili SNAPPER_* servono solo ai test e alla prova generale di aggiorna.sh.
APPDIR="${SNAPPER_APP:-$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")}"
PHP="$(command -v php || echo /usr/bin/php)"
_php=("$PHP")
# config.php appartiene all'utente web: root non deve eseguirlo con i suoi privilegi
if [ "$(id -u)" -eq 0 ]; then _php=(runuser -u www-data -- "$PHP"); fi
mapfile -t _p < <(cd / && "${_php[@]}" -r 'require $argv[1]; echo DATA_DIR, "\n", ARCH_DIR, "\n", DB_PATH, "\n";' "$APPDIR/config.php")
DATA="${SNAPPER_DATA:-${_p[0]:-}}"
ARCH="${SNAPPER_ARCH:-${_p[1]:-}}"
DB="${SNAPPER_DB:-${_p[2]:-}}"
for _x in "$DATA" "$ARCH" "$DB"; do
  case "$_x" in
    /?*) ;;
    *) echo "percorsi non leggibili da $APPDIR/config.php" >&2; exit 1 ;;
  esac
done
unset _p _php _x

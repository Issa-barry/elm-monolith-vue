#!/usr/bin/env bash
# Contrôle la connexion SSH vers Hostinger avant toute action sur le serveur.
#
# Écrit resultat=<ok|reseau|cle|acces|autre> dans $GITHUB_OUTPUT :
# - reseau : serveur injoignable (délai dépassé, refus, coupure, DNS). Nouvelles tentatives avec
#   délais croissants, puis IP publique du runner affichée pour le support Hostinger. Seul ce
#   résultat déclenche la relance automatique du workflow sur un nouveau runner.
# - cle    : clé du serveur différente de celle du secret KNOWN_HOSTS. Aucune nouvelle tentative.
# - acces  : clé privée refusée ou compte SSH désactivé. Aucune nouvelle tentative.
# - autre  : erreur non reconnue. Aucune nouvelle tentative.
#
# Ni l'adresse IP du serveur ni l'empreinte de sa clé ne sont écrites dans le journal (dépôt
# public, et une empreinte suffit à retrouver le serveur) : seule l'IP du runner est affichée.
#
# Réglages pour les tests : SSH_CONFIG, SSH_ALIAS, DELAIS_TENTATIVES (secondes entre deux essais),
# URL_IP_PUBLIQUE (vide = pas de diagnostic d'IP).
set -uo pipefail

SSH_CONFIG="${SSH_CONFIG:-$HOME/.ssh/config}"
SSH_ALIAS="${SSH_ALIAS:-hostinger}"
DELAIS_TENTATIVES="${DELAIS_TENTATIVES-10 20 40 60 90}"
URL_IP_PUBLIQUE="${URL_IP_PUBLIQUE-https://api.ipify.org}"
TEMOIN="elm-ssh-ok"

masquer() {
    sed -E 's#SHA256:[A-Za-z0-9+/=]+#SHA256:<empreinte masquée>#g; s/([0-9]{1,3}\.){3}[0-9]{1,3}/<adresse masquée>/g; s/\[?[0-9a-fA-F]{0,4}(:[0-9a-fA-F]{0,4}){2,7}\]?/<adresse masquée>/g'
}

classer_erreur() {
    local message="$1"
    if grep -qiE 'Host key verification failed|HOST IDENTIFICATION HAS CHANGED|host key for .* (has changed|is not known)|No [A-Za-z0-9-]+ host key is known' <<< "$message"; then
        echo cle
    elif grep -qiE 'Permission denied|Too many authentication failures|nologin|account is currently not available|Authentication failed' <<< "$message"; then
        echo acces
    elif grep -qiE 'timed out|Connection refused|No route to host|Network is unreachable|Connection closed|Connection reset|kex_exchange_identification|banner exchange|Could not resolve hostname|name resolution|Name or service not known|Broken pipe|mux_client' <<< "$message"; then
        echo reseau
    else
        echo autre
    fi
}

ecrire_resultat() {
    echo "resultat=$1" >> "${GITHUB_OUTPUT:-/dev/null}"
}

ip_du_runner() {
    [ -n "$URL_IP_PUBLIQUE" ] || return 0
    local ip
    ip="$(curl -s --max-time 10 "$URL_IP_PUBLIQUE" 2>/dev/null || true)"
    if [[ "$ip" =~ ^[0-9a-fA-F.:]+$ ]]; then
        echo "IP publique du runner GitHub : $ip (à transmettre au support Hostinger si ces échecs se répètent)."
    else
        echo "IP publique du runner GitHub : non déterminée."
    fi
}

controler() {
    local -a delais
    read -r -a delais <<< "$DELAIS_TENTATIVES"
    local total=$(( ${#delais[@]} + 1 ))
    local tentative sortie code journal_erreur message type

    journal_erreur="$(mktemp)"
    for (( tentative = 1; tentative <= total; tentative++ )); do
        sortie="$(ssh -F "$SSH_CONFIG" "$SSH_ALIAS" "echo $TEMOIN" 2> "$journal_erreur")"
        code=$?
        message="$(masquer <"$journal_erreur")"

        if [ "$code" -eq 0 ] && grep -q "$TEMOIN" <<< "$sortie"; then
            rm -f "$journal_erreur"
            echo "✅ Connexion SSH établie (tentative $tentative/$total)."
            ecrire_resultat ok
            return 0
        fi

        if [ "$code" -eq 0 ]; then
            type=autre
        else
            type="$(classer_erreur "$message")"
        fi
        echo "⚠️ Tentative $tentative/$total échouée ($type, code $code) : ${message:-aucun message}"

        if [ "$type" != "reseau" ]; then
            break
        fi
        if [ "$tentative" -lt "$total" ]; then
            echo "   Nouvel essai dans ${delais[$((tentative - 1))]} s…"
            sleep "${delais[$((tentative - 1))]}"
        fi
    done
    rm -f "$journal_erreur"

    ecrire_resultat "$type"
    case "$type" in
        reseau)
            ip_du_runner
            echo "::error title=Réseau SSH::Serveur Hostinger injoignable après $total tentatives. Site non modifié (mise en maintenance non lancée)."
            ;;
        cle)
            echo "::error title=Clé du serveur::La clé présentée par le serveur ne correspond pas au secret KNOWN_HOSTS. Connexion refusée, site non modifié. Faire confirmer la nouvelle empreinte par Hostinger (ou le terminal hPanel) avant de mettre à jour le secret (docs/deploiement/hostinger.md)."
            ;;
        acces)
            echo "::error title=Accès SSH::Connexion refusée par le serveur (clé privée ou compte SSH). Site non modifié. Vérifier l'accès SSH dans hPanel."
            ;;
        *)
            echo "::error title=Connexion SSH::Échec de connexion non reconnu. Site non modifié."
            ;;
    esac
    return 1
}

if [ "${BASH_SOURCE[0]}" = "$0" ]; then
    controler
fi

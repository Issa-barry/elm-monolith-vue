#!/usr/bin/env bash
# Tests hors réseau des scripts de connexion SSH des déploiements Hostinger.
# Lancement : bash .github/scripts/tests/hostinger-ssh.test.sh
# Seule connexion tentée : 127.0.0.1 sur le port 1 (refusée), pour vérifier les nouvelles
# tentatives et le classement « reseau ».
set -uo pipefail

RACINE="$(cd "$(dirname "${BASH_SOURCE[0]}")/../../.." && pwd)"
CONFIG_SH="$RACINE/.github/scripts/hostinger-ssh-config.sh"
CHECK_SH="$RACINE/.github/scripts/hostinger-ssh-check.sh"
TRAVAIL="$(mktemp -d)"
trap 'rm -rf "$TRAVAIL"' EXIT

echecs=0
reussites=0

verifier() {
    local description="$1"
    shift
    if "$@"; then
        reussites=$((reussites + 1))
        echo "  ok   $description"
    else
        echecs=$((echecs + 1))
        echo "  ÉCHEC $description"
    fi
}

contient() { grep -qF -- "$2" <<< "$1"; }
ne_contient_pas() { ! grep -qF -- "$2" <<< "$1"; }

ssh-keygen -q -t ed25519 -N '' -C test-deploiement -f "$TRAVAIL/cle_privee" > /dev/null
ssh-keygen -q -t ed25519 -N '' -C test-serveur -f "$TRAVAIL/cle_serveur" > /dev/null
CLE_PRIVEE="$(cat "$TRAVAIL/cle_privee")"
CLE_SERVEUR="$(cut -d' ' -f1,2 "$TRAVAIL/cle_serveur.pub")"

preparer() {
    local dossier="$1"
    shift
    env -i PATH="$PATH" HOME="$TRAVAIL" SSH_DIR="$dossier" \
        SECRET_PREFIX=HOSTINGER_TEST ENVIRONNEMENT_GITHUB=test_elm SSH_CONNECT_TIMEOUT=5 \
        "$@" bash "$CONFIG_SH" 2>&1
}

echo "Préparation SSH (hostinger-ssh-config.sh)"

sortie="$(preparer "$TRAVAIL/a" DEPLOY_HOST=127.0.0.1 DEPLOY_SSH_PORT=1)"
code=$?
verifier "secrets absents : arrêt" test "$code" -ne 0
verifier "secrets absents : titre Secret manquant" contient "$sortie" "::error title=Secret manquant::"
verifier "secrets absents : liste les trois secrets manquants" contient "$sortie" "HOSTINGER_TEST_SSH_USER HOSTINGER_TEST_SSH_PRIVATE_KEY HOSTINGER_TEST_KNOWN_HOSTS"
verifier "secrets absents : renvoie à la procédure" contient "$sortie" "docs/deploiement/hostinger.md"
verifier "secrets absents : aucune configuration écrite" test ! -e "$TRAVAIL/a/config"

sortie="$(preparer "$TRAVAIL/b" DEPLOY_HOST=127.0.0.1 DEPLOY_SSH_PORT=1 DEPLOY_SSH_USER=u \
    DEPLOY_SSH_PRIVATE_KEY="$CLE_PRIVEE" DEPLOY_KNOWN_HOSTS="[autre.exemple]:1 $CLE_SERVEUR")"
code=$?
verifier "known_hosts sans ce serveur : arrêt" test "$code" -ne 0
verifier "known_hosts sans ce serveur : titre Clé du serveur" contient "$sortie" "::error title=Clé du serveur::"
verifier "known_hosts sans ce serveur : aucune configuration écrite" test ! -e "$TRAVAIL/b/config"

sortie="$(preparer "$TRAVAIL/c" DEPLOY_HOST=127.0.0.1 DEPLOY_SSH_PORT=1 DEPLOY_SSH_USER=u \
    DEPLOY_SSH_PRIVATE_KEY="pas une clé" DEPLOY_KNOWN_HOSTS="[127.0.0.1]:1 $CLE_SERVEUR")"
code=$?
verifier "clé privée illisible : arrêt" test "$code" -ne 0
verifier "clé privée illisible : message explicite" contient "$sortie" "HOSTINGER_TEST_SSH_PRIVATE_KEY n'est pas une clé privée"

sortie="$(preparer "$TRAVAIL/d" DEPLOY_HOST=127.0.0.1 DEPLOY_SSH_PORT=abc DEPLOY_SSH_USER=u \
    DEPLOY_SSH_PRIVATE_KEY="$CLE_PRIVEE" DEPLOY_KNOWN_HOSTS="[127.0.0.1]:1 $CLE_SERVEUR")"
code=$?
verifier "port non numérique : arrêt" test "$code" -ne 0

# Entrée hachée (ssh-keyscan -H) et fins de ligne Windows collées dans le secret.
printf '[127.0.0.1]:1 %s\n' "$CLE_SERVEUR" > "$TRAVAIL/kh_hache"
ssh-keygen -H -f "$TRAVAIL/kh_hache" > /dev/null 2>&1
KH_HACHE="$(sed 's/$/\r/' "$TRAVAIL/kh_hache")"
sortie="$(preparer "$TRAVAIL/e" DEPLOY_HOST=127.0.0.1 DEPLOY_SSH_PORT=1 DEPLOY_SSH_USER=deployeur \
    DEPLOY_SSH_PRIVATE_KEY="$CLE_PRIVEE" DEPLOY_KNOWN_HOSTS="$KH_HACHE")"
code=$?
verifier "secrets complets (entrée hachée, CRLF) : succès" test "$code" -eq 0
verifier "secrets complets : aucune empreinte affichée" ne_contient_pas "$sortie" "SHA256:"
verifier "clé privée en 600" test -f "$TRAVAIL/e/hostinger_key"
resolu="$(ssh -G -F "$TRAVAIL/e/config" hostinger 2>/dev/null)"
verifier "alias hostinger : hôte" contient "$resolu" "hostname 127.0.0.1"
verifier "alias hostinger : port" contient "$resolu" "port 1"
verifier "alias hostinger : utilisateur" contient "$resolu" "user deployeur"
verifier "alias hostinger : clé d'hôte stricte" contient "$resolu" "stricthostkeychecking true"
verifier "alias hostinger : jamais d'ajout automatique de clé d'hôte" contient "$resolu" "updatehostkeys false"
verifier "alias hostinger : mode non interactif" contient "$resolu" "batchmode yes"
verifier "alias hostinger : connexion partagée" contient "$resolu" "controlmaster auto"

sortie="$(preparer "$TRAVAIL/f" DEPLOY_HOST=serveur.exemple DEPLOY_SSH_PORT=22 DEPLOY_SSH_USER=u \
    DEPLOY_SSH_PRIVATE_KEY="$CLE_PRIVEE" DEPLOY_KNOWN_HOSTS="serveur.exemple $CLE_SERVEUR")"
code=$?
verifier "port 22 : entrée sans crochets acceptée" test "$code" -eq 0

echo "Classement des erreurs (hostinger-ssh-check.sh)"
# shellcheck source=SCRIPTDIR/../hostinger-ssh-check.sh
source "$CHECK_SH"

classe() { test "$(classer_erreur "$1")" = "$2"; }
verifier "délai dépassé → reseau" classe "ssh: connect to host *** port ***: Connection timed out" reseau
verifier "refus → reseau" classe "ssh: connect to host *** port ***: Connection refused" reseau
verifier "coupure à l'échange de bannière → reseau" classe "kex_exchange_identification: read: Connection reset by peer" reseau
verifier "fermeture par le serveur → reseau" classe "Connection closed by <adresse masquée> port 65002" reseau
verifier "DNS → reseau" classe "ssh: Could not resolve hostname x: Temporary failure in name resolution" reseau
verifier "clé du serveur changée → cle" classe "@@@ WARNING: REMOTE HOST IDENTIFICATION HAS CHANGED! @@@
Host key verification failed." cle
verifier "clé du serveur inconnue → cle" classe "No ED25519 host key is known for [x]:1 and you have requested strict checking.
Host key verification failed." cle
verifier "clé privée refusée → acces" classe "u@x: Permission denied (publickey)." acces
verifier "compte désactivé (incident du 14/11) → acces" classe "/sbin/nologin: No such file or directory" acces
verifier "message inconnu → autre" classe "quelque chose d'imprévu" autre

masque="$(printf 'Connection closed by 82.25.113.7 port 65002\nfrom 2a02:4780:a:1::7 ok\nThe fingerprint for the ED25519 key sent by the remote host is\nSHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU.\n' | masquer)"
verifier "empreinte de la clé du serveur masquée" ne_contient_pas "$masque" "+DiY3wvvV6TuJJhbpZisF"
verifier "adresse IPv4 du serveur masquée" ne_contient_pas "$masque" "82.25.113.7"
verifier "adresse IPv6 du serveur masquée" ne_contient_pas "$masque" "2a02:4780"
verifier "port conservé" contient "$masque" "port 65002"

echo "Contrôle de connexion contre un port fermé (127.0.0.1:1)"
sortie_github="$TRAVAIL/github_output"
: > "$sortie_github"
debut=$SECONDS
sortie="$(env -i PATH="$PATH" HOME="$TRAVAIL" GITHUB_OUTPUT="$sortie_github" \
    SSH_CONFIG="$TRAVAIL/e/config" DELAIS_TENTATIVES="1 2" URL_IP_PUBLIQUE= \
    bash "$CHECK_SH" 2>&1)"
code=$?
duree=$((SECONDS - debut))
verifier "port fermé : échec" test "$code" -ne 0
verifier "port fermé : résultat reseau" contient "$(cat "$sortie_github")" "resultat=reseau"
verifier "port fermé : trois tentatives" contient "$sortie" "Tentative 3/3 échouée (reseau"
verifier "port fermé : délais croissants respectés (≥ 3 s)" test "$duree" -ge 3
verifier "port fermé : titre Réseau SSH" contient "$sortie" "::error title=Réseau SSH::"
verifier "port fermé : site déclaré non modifié" contient "$sortie" "Site non modifié"
verifier "port fermé : adresse du serveur jamais écrite" ne_contient_pas "$sortie" "127.0.0.1"

echo
echo "$reussites réussis, $echecs échoués"
[ "$echecs" -eq 0 ]

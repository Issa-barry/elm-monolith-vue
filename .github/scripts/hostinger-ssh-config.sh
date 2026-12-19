#!/usr/bin/env bash
# Prépare la connexion SSH vers un site Hostinger, sans aucun accès réseau :
# clé privée, clé publique du serveur (known_hosts) et configuration commune à ssh et rsync.
#
# La clé du serveur vient uniquement du secret <PREFIXE>_KNOWN_HOSTS, vérifié à la main une fois
# (docs/deploiement/hostinger.md#clé-du-serveur-known_hosts). Elle n'est jamais lue depuis le
# réseau : si le secret manque, ou ne contient pas ce serveur, le déploiement s'arrête ici, avant
# toute connexion.
#
# Variables attendues : SECRET_PREFIX (ex. HOSTINGER_FORMATION), ENVIRONNEMENT_GITHUB,
# DEPLOY_HOST, DEPLOY_SSH_PORT, DEPLOY_SSH_USER, DEPLOY_SSH_PRIVATE_KEY, DEPLOY_KNOWN_HOSTS.
# SSH_DIR (défaut ~/.ssh) et SSH_CONNECT_TIMEOUT (défaut 20 s) servent aux tests locaux.
set -euo pipefail

SSH_DIR="${SSH_DIR:-$HOME/.ssh}"
SSH_ALIAS="hostinger"
PROCEDURE="docs/deploiement/hostinger.md, section « Clé du serveur (known_hosts) »"

: "${SECRET_PREFIX:?SECRET_PREFIX manquant}"
: "${ENVIRONNEMENT_GITHUB:?ENVIRONNEMENT_GITHUB manquant}"

erreur() {
    echo "::error title=$1::$2"
    exit 1
}

manquants=()
for suffixe in HOST SSH_PORT SSH_USER SSH_PRIVATE_KEY KNOWN_HOSTS; do
    variable="DEPLOY_${suffixe}"
    if [ -z "${!variable:-}" ]; then
        manquants+=("${SECRET_PREFIX}_${suffixe}")
    fi
done

if [ "${#manquants[@]}" -gt 0 ]; then
    erreur "Secret manquant" "Secret(s) absent(s) de l'environnement GitHub ${ENVIRONNEMENT_GITHUB} : ${manquants[*]}. Déploiement arrêté avant toute connexion, site non modifié. Procédure : ${PROCEDURE}."
fi

if ! [[ "$DEPLOY_SSH_PORT" =~ ^[0-9]+$ ]]; then
    erreur "Secret invalide" "${SECRET_PREFIX}_SSH_PORT doit être un numéro de port."
fi

mkdir -p "$SSH_DIR"
chmod 700 "$SSH_DIR"

printf '%s\n' "$DEPLOY_SSH_PRIVATE_KEY" | tr -d '\r' > "$SSH_DIR/hostinger_key"
chmod 600 "$SSH_DIR/hostinger_key"
if ! ssh-keygen -y -f "$SSH_DIR/hostinger_key" > /dev/null 2>&1; then
    erreur "Secret invalide" "${SECRET_PREFIX}_SSH_PRIVATE_KEY n'est pas une clé privée OpenSSH lisible."
fi

printf '%s\n' "$DEPLOY_KNOWN_HOSTS" | tr -d '\r' > "$SSH_DIR/known_hosts"
chmod 644 "$SSH_DIR/known_hosts"

if [ "$DEPLOY_SSH_PORT" = "22" ]; then
    entree="$DEPLOY_HOST"
else
    entree="[$DEPLOY_HOST]:$DEPLOY_SSH_PORT"
fi

# Aucune empreinte n'est affichée : le dépôt est public, et une empreinte de clé d'hôte suffit à
# retrouver l'adresse du serveur dans les moteurs de recherche d'équipements exposés.
if ! ssh-keygen -F "$entree" -f "$SSH_DIR/known_hosts" > /dev/null 2>&1; then
    erreur "Clé du serveur" "${SECRET_PREFIX}_KNOWN_HOSTS ne contient aucune clé pour ce serveur et ce port (entrée attendue : [hôte]:port, ou l'hôte seul pour le port 22). Déploiement arrêté avant toute connexion. Procédure : ${PROCEDURE}."
fi

# Une seule connexion SSH, partagée par toutes les étapes du job (ControlMaster) : la première
# commande l'ouvre, les suivantes, rsync compris, la réutilisent tant qu'elle vit. Si elle tombe,
# la commande suivante en ouvre une nouvelle.
# StrictHostKeyChecking yes + UpdateHostKeys no : une clé de serveur absente ou différente de
# celle du secret est refusée, jamais ajoutée automatiquement.
cat > "$SSH_DIR/config" << CONFIG
Host ${SSH_ALIAS}
    HostName ${DEPLOY_HOST}
    Port ${DEPLOY_SSH_PORT}
    User ${DEPLOY_SSH_USER}
    IdentityFile ${SSH_DIR}/hostinger_key
    IdentitiesOnly yes
    UserKnownHostsFile ${SSH_DIR}/known_hosts
    GlobalKnownHostsFile /dev/null
    StrictHostKeyChecking yes
    UpdateHostKeys no
    BatchMode yes
    ConnectTimeout ${SSH_CONNECT_TIMEOUT:-20}
    ServerAliveInterval 30
    ServerAliveCountMax 6
    ControlMaster auto
    ControlPath ${SSH_DIR}/cm-%C
    ControlPersist 15m
CONFIG
chmod 600 "$SSH_DIR/config"

echo "✅ Connexion SSH préparée (clé privée, clé du serveur vérifiée par le secret, connexion partagée)."

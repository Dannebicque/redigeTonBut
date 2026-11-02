#!/usr/bin/env bash

set -Eeuo pipefail

# ================================================================
# Synchronisation de la base de données PROD → LOCAL
#
# 1. Charge .env.db.local
# 2. Vérifie Docker, sshpass et la connexion SSH
# 3. Sauvegarde la BDD locale actuelle
# 4. Extrait la BDD de production via SSH
# 5. Conserve le dump PROD physiquement
# 6. Vérifie l'intégrité du dump
# 7. Supprime et recrée la BDD locale
# 8. Importe le dump de production
# ================================================================


# ----------------------------------------------------------------
# Configuration
# ----------------------------------------------------------------

ENV_FILE="${ENV_FILE:-.env.db.local}"

if [[ -f "${ENV_FILE}" ]]; then
    set -a
    source "${ENV_FILE}"
    set +a
else
    echo "❌ Fichier de configuration ${ENV_FILE} introuvable."
    exit 1
fi


# ----------------------------------------------------------------
# Variables obligatoires
# ----------------------------------------------------------------

REMOTE_HOST="${REMOTE_HOST:?REMOTE_HOST manquant}"
REMOTE_SSH_PASSWORD="${REMOTE_SSH_PASSWORD:?REMOTE_SSH_PASSWORD manquant}"

REMOTE_DB="${REMOTE_DB:?REMOTE_DB manquant}"
REMOTE_DB_USER="${REMOTE_DB_USER:?REMOTE_DB_USER manquant}"
REMOTE_DB_PASSWORD="${REMOTE_DB_PASSWORD:?REMOTE_DB_PASSWORD manquant}"

LOCAL_CONTAINER="${LOCAL_CONTAINER:-orebut-db}"
LOCAL_DB="${LOCAL_DB:-orebut2021}"
LOCAL_DB_USER="${LOCAL_DB_USER:-root}"
LOCAL_DB_PASSWORD="${LOCAL_DB_PASSWORD:?LOCAL_DB_PASSWORD manquant}"


# ----------------------------------------------------------------
# Répertoires de sauvegarde
# ----------------------------------------------------------------

BACKUP_DIR="${BACKUP_DIR:-var/db-backups}"

LOCAL_BACKUP_DIR="${BACKUP_DIR}/local"
REMOTE_BACKUP_DIR="${BACKUP_DIR}/remote"

DATE=$(date +"%Y%m%d-%H%M%S")

LOCAL_BACKUP="${LOCAL_BACKUP_DIR}/${LOCAL_DB}-${DATE}.sql.gz"
REMOTE_BACKUP="${REMOTE_BACKUP_DIR}/${REMOTE_DB}-${DATE}.sql.gz"

mkdir -p \
    "${LOCAL_BACKUP_DIR}" \
    "${REMOTE_BACKUP_DIR}"


# ----------------------------------------------------------------
# Gestion des erreurs
# ----------------------------------------------------------------

error_handler() {
    local exit_code=$?

    echo
    echo "========================================================"
    echo " ❌ Une erreur est survenue"
    echo "========================================================"
    echo
    echo "Code de sortie : ${exit_code}"

    exit "${exit_code}"
}

trap error_handler ERR


# ----------------------------------------------------------------
# Présentation
# ----------------------------------------------------------------

echo
echo "========================================================"
echo " Synchronisation base de données PROD → LOCAL"
echo "========================================================"
echo
echo " Source : ${REMOTE_HOST}:${REMOTE_DB}"
echo " Cible  : ${LOCAL_CONTAINER}:${LOCAL_DB}"
echo


# ----------------------------------------------------------------
# Vérification des outils
# ----------------------------------------------------------------

echo "🔧 Vérification des outils..."

if ! command -v docker >/dev/null 2>&1; then
    echo "❌ Docker est introuvable."
    exit 1
fi

if ! command -v sshpass >/dev/null 2>&1; then
    echo "❌ sshpass est introuvable."
    echo
    echo "Sur macOS :"
    echo "  brew install sshpass"
    exit 1
fi

if ! command -v gzip >/dev/null 2>&1; then
    echo "❌ gzip est introuvable."
    exit 1
fi

echo "   ✓ docker"
echo "   ✓ sshpass"
echo "   ✓ gzip"


# ----------------------------------------------------------------
# Vérification Docker
# ----------------------------------------------------------------

echo
echo "🐳 Vérification du conteneur MySQL local..."

if ! docker ps --format '{{.Names}}' | grep -qx "${LOCAL_CONTAINER}"; then
    echo
    echo "❌ Le conteneur ${LOCAL_CONTAINER} n'est pas démarré."
    exit 1
fi

echo "   ✓ ${LOCAL_CONTAINER} est démarré"


# ----------------------------------------------------------------
# Vérification SSH
# ----------------------------------------------------------------

echo
echo "🔑 Vérification de la connexion SSH..."

SSHPASS="${REMOTE_SSH_PASSWORD}" \
    sshpass -e ssh \
        -o ConnectTimeout=10 \
        -o StrictHostKeyChecking=accept-new \
        "${REMOTE_HOST}" \
        "true"

echo "   ✓ connexion SSH OK"


# ----------------------------------------------------------------
# Sauvegarde de la base locale
# ----------------------------------------------------------------

echo
echo "💾 Sauvegarde de la base locale actuelle..."

docker exec "${LOCAL_CONTAINER}" \
    mysqldump \
        -u"${LOCAL_DB_USER}" \
        -p"${LOCAL_DB_PASSWORD}" \
        --single-transaction \
        --quick \
        --routines \
        --triggers \
        "${LOCAL_DB}" \
    | gzip > "${LOCAL_BACKUP}"


# Vérification du fichier

if [[ ! -s "${LOCAL_BACKUP}" ]]; then
    echo
    echo "❌ La sauvegarde locale est vide."

    rm -f "${LOCAL_BACKUP}"

    exit 1
fi


# Vérification gzip

if ! gzip -t "${LOCAL_BACKUP}"; then
    echo
    echo "❌ La sauvegarde locale est corrompue."

    rm -f "${LOCAL_BACKUP}"

    exit 1
fi


LOCAL_SIZE=$(du -h "${LOCAL_BACKUP}" | cut -f1)

echo "   ✓ sauvegarde effectuée"
echo "   ✓ ${LOCAL_BACKUP}"
echo "   ✓ taille : ${LOCAL_SIZE}"


# ----------------------------------------------------------------
# Extraction de la base de production
# ----------------------------------------------------------------

echo
echo "📥 Extraction de la base de production..."
echo
echo "   Cette opération peut prendre quelques instants."


SSHPASS="${REMOTE_SSH_PASSWORD}" \
    sshpass -e ssh \
        -o ConnectTimeout=10 \
        -o StrictHostKeyChecking=accept-new \
        "${REMOTE_HOST}" \
        "MYSQL_PWD='${REMOTE_DB_PASSWORD}' \
        mysqldump \
            -u '${REMOTE_DB_USER}' \
            --single-transaction \
            --quick \
            --routines \
            --triggers \
            '${REMOTE_DB}'" \
    | gzip > "${REMOTE_BACKUP}"


# ----------------------------------------------------------------
# Vérification du dump distant
# ----------------------------------------------------------------

echo
echo "🔎 Vérification du dump de production..."


if [[ ! -s "${REMOTE_BACKUP}" ]]; then
    echo
    echo "❌ Le dump de production est vide."

    rm -f "${REMOTE_BACKUP}"

    exit 1
fi


if ! gzip -t "${REMOTE_BACKUP}"; then
    echo
    echo "❌ Le dump de production est corrompu."

    rm -f "${REMOTE_BACKUP}"

    exit 1
fi


REMOTE_SIZE=$(du -h "${REMOTE_BACKUP}" | cut -f1)

echo "   ✓ archive gzip valide"
echo "   ✓ ${REMOTE_BACKUP}"
echo "   ✓ taille : ${REMOTE_SIZE}"


# ----------------------------------------------------------------
# Recréation de la base locale
# ----------------------------------------------------------------

echo
echo "♻️  Recréation de la base locale ${LOCAL_DB}..."

docker exec "${LOCAL_CONTAINER}" \
    mysql \
        -u"${LOCAL_DB_USER}" \
        -p"${LOCAL_DB_PASSWORD}" \
        -e "
            DROP DATABASE IF EXISTS \`${LOCAL_DB}\`;

            CREATE DATABASE \`${LOCAL_DB}\`
            CHARACTER SET utf8mb4
            COLLATE utf8mb4_unicode_ci;
        "

echo "   ✓ base recréée"


# ----------------------------------------------------------------
# Import du dump de production
# ----------------------------------------------------------------

echo
echo "📦 Import du dump de production..."

gunzip -c "${REMOTE_BACKUP}" \
    | LC_ALL=C sed -e '1{/^\/\*M!999999\\-/d;}' \
    | docker exec -i "${LOCAL_CONTAINER}" \
        mysql \
            -u"${LOCAL_DB_USER}" \
            -p"${LOCAL_DB_PASSWORD}" \
            "${LOCAL_DB}"

echo "   ✓ import terminé"


# ----------------------------------------------------------------
# Terminé
# ----------------------------------------------------------------

echo
echo "========================================================"
echo " ✅ Synchronisation terminée"
echo "========================================================"
echo
echo "Base locale :"
echo "   ${LOCAL_DB}"
echo
echo "Sauvegarde de l'ancienne base locale :"
echo "   ${LOCAL_BACKUP}"
echo "   ${LOCAL_SIZE}"
echo
echo "Dump de production conservé :"
echo "   ${REMOTE_BACKUP}"
echo "   ${REMOTE_SIZE}"
echo

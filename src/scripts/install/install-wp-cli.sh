#!/bin/bash

VERSION='0.0.2 - Dec 20, 2026'

WHITE='\033[1;37m'
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[0;33m'
BLUE='\033[0;33m'
NC='\033[0m' # No Color

echo -ne "${YELLOW}"
echo -e "┌──────────────────────────────────────────────────────────────────────────────┐"
echo "│ Reqad install script for wp-cli                 version ${VERSION} │"
echo -e "└──────────────────────────────────────────────────────────────────────────────┘\n"
echo -ne "${NC}"

if [ "$EUID" -ne 0 ]
    then echo "Please run as root"  1>&2
    exit 1
fi



#######################################################################################
#
#  wp-cli

# The packaged wp-cli (/usr/bin/wp, rpm wp-cli from EPEL, kept current by dnf).
# An old downloaded phar in /usr/local/bin/wp becomes a link to it.
echo -n "Installing wp-cli                   "
(
	rpm -q wp-cli >/dev/null 2>&1 || dnf -y install wp-cli
	bash /usr/local/reqad/scripts/update/setup_wp_cli.sh
) >> ./install_reqad.log 2>&1
if [ -x /usr/bin/wp ]; then
	echo -e "[ ${GREEN}OK${NC} ]"
else
	echo -e "[ ${RED}FAILED${NC} ]"
fi

if [ $(grep -e '^wptoolkit=' /usr/local/reqad/etc/server-software.ini | wc -l) -eq 0 ]; then
	#sed -i '/\[reqad\]/a\wptoolkit=1' /usr/local/reqad/etc/server-software.ini
	sed -i '/accounts=/a\wptoolkit=1' /usr/local/reqad/etc/server-software.ini
fi

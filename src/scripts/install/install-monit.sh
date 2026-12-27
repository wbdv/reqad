#!/bin/bash

VERSION='0.0.5 - Dec 20, 2026'

WHITE='\033[1;37m'
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[0;33m'
BLUE='\033[0;33m'
NC='\033[0m' # No Color

echo -ne "${YELLOW}"
echo -e "┌──────────────────────────────────────────────────────────────────────────────┐"
echo "│ Reqad install script for monit                  version ${VERSION} │"
echo -e "└──────────────────────────────────────────────────────────────────────────────┘\n"
echo -ne "${NC}"

if [ "$EUID" -ne 0 ]
    then echo "Please run as root"  1>&2
    exit 1
fi



#######################################################################################
#
#  mont

if [ "$(systemctl is-active monit)" == "inactive" ]; then
        #echo "Dovecot is not active"
    if [ "$(systemctl list-unit-files "monit.service" | grep "monit.service" | awk {'print $2'})" == "disabled" ]; then
                #echo -n "Enabling monit                "
        (systemctl enable --now monit) >> ./install_reqad.log 2>&1
        #echo -e "[ ${GREEN}OK${NC} ]"
        else
                #echo -n "Starting monit                "
        (systemctl start monit) >> ./install_reqad.log 2>&1
        #echo -e "[ ${GREEN}OK${NC} ]"
    fi
fi

if [ "$(systemctl is-active monit)" == "inactive" ]; then
    echo -n "Installing monit                    "
        (
                dnf -y install monit
                cat /usr/local/reqad/scripts/install/config/monit.txt > /etc/monit.d/custom
                SHORTHOST=$(hostname -s)
                sed -i "s/\$HOST/${SHORTHOST}/" /etc/monit.d/custom
                # Apache alone serves the sites (apache_modphp, apache_phpfpm): watch
                # httpd, not nginx (the panel's nginx is reqad.service, watched above)
                TPL=$(grep -e '^template=' /usr/local/reqad/etc/server-software.ini | awk -F= {'print $2'})
                if [ "${TPL#apache_}" != "${TPL}" ]; then
                    sed -i -e 's|^check process nginx with pidfile /var/run/nginx.pid|check process httpd with pidfile /run/httpd/httpd.pid|' \
                           -e 's|"/usr/bin/systemctl start nginx"|"/usr/bin/systemctl start httpd"|' \
                           -e 's|"/usr/bin/systemctl stop nginx"|"/usr/bin/systemctl stop httpd"|' \
                           -e 's|if failed host localhost port 80 protocol http for 2 cycles then restart|if failed host 127.0.0.1 port 80 type tcp for 2 cycles then restart|' /etc/monit.d/custom
                    # (Apache's default host answers 403, which monit's http test counts as down)
                fi
                # the default pool's socket is where www.conf says (apache_phpfpm: /run/php-fpm/www.sock)
                WWW_SOCK=$(awk -F' *= *' '/^listen *=/ {print $2; exit}' /etc/php-fpm.d/www.conf 2>/dev/null)
                if [ -n "${WWW_SOCK}" ] && [ "${WWW_SOCK#/}" != "${WWW_SOCK}" ]; then
                    sed -i "s|if failed unixsocket /run/php-fpm.sock then restart|if failed unixsocket ${WWW_SOCK} then restart|" /etc/monit.d/custom
                fi
                #sed -i 's/^set httpd port/#set httpd port/' /etc/monitrc
                #sed -i 's/^    use address localhost/#    use address localhost/' /etc/monitrc
                #sed -i 's/^    allow localhost/#    allow localhost/' /etc/monitrc
                sed -i 's/^    allow admin:monit/#    allow admin:monit/' /etc/monitrc
        ) >> ./install_reqad.log 2>&1
fi
if [ "$(systemctl is-active monit)" == "inactive" ]; then
        (systemctl enable --now monit.service) >> ./install_reqad.log 2>&1
        if [ "$(systemctl is-active monit)" == "active" ]; then
        echo -ne "[ ${GREEN}OK${NC} ]"
    else
        echo -e "[ ${RED}ERROR${NC} ]"
        systemctl status monit
        exit
    fi
else
    echo -ne "[${GREEN} RUNNING ${NC}] "
    echo -n 'monit '
    echo -n `rpm -qi monit | grep 'Version' | awk {'print $3'}`
fi
echo

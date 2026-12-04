#!/usr/bin/env bash
# Подготовка свежей Ubuntu VM (Oracle Always Free, ARM) под Docker.
# Запуск на сервере:  bash setup-vm.sh
set -euo pipefail

sudo apt-get update
sudo apt-get install -y ca-certificates curl

# Docker + плагин docker compose
curl -fsSL https://get.docker.com | sudo sh
sudo usermod -aG docker "$USER"

# Oracle Ubuntu по умолчанию режет входящие порты правилами iptables,
# правила из панели Oracle на это не влияют. Открываем HTTP/HTTPS и сохраняем.
sudo iptables -I INPUT -p tcp -m multiport --dports 80,443 -j ACCEPT
sudo DEBIAN_FRONTEND=noninteractive apt-get install -y iptables-persistent
sudo netfilter-persistent save

echo "Готово. Выйдите из SSH и зайдите снова, чтобы группа docker применилась."

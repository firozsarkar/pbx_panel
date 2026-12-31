```bash
cd /var/www/html/
wget https://raw.githubusercontent.com/firozsarkar/pbx_panel/refs/heads/main/run1.php
wget https://raw.githubusercontent.com/firozsarkar/pbx_panel/refs/heads/main/livecall.php
wget https://raw.githubusercontent.com/firozsarkar/pbx_panel/refs/heads/main/mod_xml_curl.php
wget https://raw.githubusercontent.com/firozsarkar/pbx_panel/refs/heads/main/status_gateway.php
wget https://raw.githubusercontent.com/firozsarkar/pbx_panel/refs/heads/main/status_extension.php
wget https://raw.githubusercontent.com/firozsarkar/pbx_panel/refs/heads/main/upload_api.php
wget https://raw.githubusercontent.com/firozsarkar/pbx_panel/refs/heads/main/voice_play.php
wget https://raw.githubusercontent.com/firozsarkar/pbx_panel/refs/heads/main/reload.php
wget https://raw.githubusercontent.com/firozsarkar/pbx_panel/refs/heads/main/cdr_log.php
wget https://raw.githubusercontent.com/firozsarkar/pbx_panel/refs/heads/main/fail2ban.php
wget https://raw.githubusercontent.com/firozsarkar/pbx_panel/refs/heads/main/voice_play.php
wget https://raw.githubusercontent.com/firozsarkar/pbx_panel/refs/heads/main/setup_cdr.php
wget https://raw.githubusercontent.com/firozsarkar/pbx_panel/refs/heads/main/vb_worker.php


cd /etc/freeswitch/autoload_configs/
rm xml_curl.conf.xml
wget https://raw.githubusercontent.com/firozsarkar/pbx_panel/refs/heads/main/xml_curl.conf.xml
```
```bash

DOMAIN=sip.hostserverbd.com EMAIL=firoz@hostserverbd.com bash <(curl -s https://raw.githubusercontent.com/firozsarkar/pbx_panel/refs/heads/main/ssl.sh)

bash <(curl -s https://raw.githubusercontent.com/firozsarkar/pbx_panel/refs/heads/main/setup_webrtc.sh)
bash <(curl -s https://raw.githubusercontent.com/firozsarkar/pbx_panel/refs/heads/main/setup_fs_tls.sh)


```
```bash
Auto call api 

mkdir auto-api-call
cd auto-api-call
wget https://raw.githubusercontent.com/firozsarkar/pbx_panel/refs/heads/main/oc_worker.php
wget https://raw.githubusercontent.com/firozsarkar/pbx_panel/refs/heads/main/oc_setup.sh
bash oc_setup.sh

```
```bash

cd /var/www/html/
wget https://raw.githubusercontent.com/firozsarkar/pbx_panel/refs/heads/main/vb_worker1.php
cd /opt/ai_agent/
wget https://raw.githubusercontent.com/firozsarkar/pbx_panel/refs/heads/main/ai_agent.py
whet https://raw.githubusercontent.com/firozsarkar/pbx_panel/refs/heads/main/config.json

cd /etc/systemd/system/
wget https://raw.githubusercontent.com/firozsarkar/pbx_panel/refs/heads/main/ai-agent.service

```
```bash
bash <(curl -s https://raw.githubusercontent.com/firozsarkar/pbx_panel/main/run1.sh)
```

```bash
bash <(curl -s https://raw.githubusercontent.com/firozsarkar/pbx_panel/refs/heads/main/nano%20/root/pbx_permission.sh)
```




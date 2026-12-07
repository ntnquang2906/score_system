# Chỉ cho mạng nội bộ. 192.168.88.6 là cloudflared: request đi qua nó là từ Internet nên chặn
# (sau real_ip, $remote_addr đã là IP thật của người dùng, dòng deny này để phòng thiếu header).
deny  192.168.88.6;
allow 127.0.0.1;
allow 172.16.0.0/12;     # mạng docker
allow 192.168.88.0/24;   # LAN
deny  all;

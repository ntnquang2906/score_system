# Chuyển tiếp tới Keycloak (dùng chung cho các location /auth/*)
proxy_pass http://keycloak:8080;
proxy_set_header Host $http_host;
proxy_set_header X-Forwarded-For $remote_addr;   # IP thật (đã xử lý real_ip), để chống dò mật khẩu đúng người
proxy_set_header X-Forwarded-Proto $fwd_proto;
proxy_set_header X-Forwarded-Host $http_host;
proxy_buffer_size 128k;
proxy_buffers 4 256k;

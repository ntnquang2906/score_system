# Header bảo mật cho mọi phản hồi (Cloudflare đã thêm HSTS cho domain; truy cập LAN qua cổng 6868 cũng có các header này)
add_header X-Content-Type-Options "nosniff" always;
add_header X-Frame-Options "SAMEORIGIN" always;
add_header Referrer-Policy "strict-origin-when-cross-origin" always;

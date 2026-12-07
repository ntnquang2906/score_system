<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Chỉ tin X-Forwarded-* từ proxy đã biết (mặc định cloudflared 192.168.88.6). Nginx đã tự lấy IP thật
        // (real_ip) và ghi đè các header này, nên người dùng tự gửi X-Forwarded-For cũng không giả được IP.
        $middleware->trustProxies(at: array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', '192.168.88.6'))))));
        // API stateless: chưa đăng nhập => 401 JSON, không redirect tới trang login
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/');
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // API luôn trả lỗi dạng JSON (không redirect sang trang login)
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api/*') || $request->expectsJson());
    })->create();

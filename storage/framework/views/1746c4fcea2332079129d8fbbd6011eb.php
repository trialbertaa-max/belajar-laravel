<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo e($appName); ?> — API Swagger Docs</title>
    <link rel="stylesheet" href="<?php echo e(asset('vendor/swagger-ui/swagger-ui.css')); ?>">
    <style>
        html, body {
            margin: 0;
            padding: 0;
            background: #f8fafc;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
        }
        .hyu-swagger-banner {
            background: #0f172a;
            color: #f8fafc;
            padding: 12px 24px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            border-bottom: 2px solid #38bdf8;
        }
        .hyu-swagger-banner h1 {
            margin: 0;
            font-size: 16px;
            font-weight: 700;
            letter-spacing: 0.02em;
        }
        .hyu-swagger-banner a {
            color: #38bdf8;
            text-decoration: none;
            font-size: 13px;
            margin-left: 16px;
        }
        .hyu-swagger-banner a:hover {
            text-decoration: underline;
        }
    </style>
</head>
<body>
    <div class="hyu-swagger-banner">
        <h1>Hyu PACS &amp; MCU Integration API (OpenAPI 3.0)</h1>
        <div>
            <a href="<?php echo e(route('api.openapi')); ?>" target="_blank">openapi.json</a>
            <a href="<?php echo e(route('system.start')); ?>">System Start</a>
            <a href="<?php echo e(route('scans.index')); ?>">Patient Dashboard</a>
        </div>
    </div>

    <div id="swagger-ui"></div>

    <script src="<?php echo e(asset('vendor/swagger-ui/swagger-ui-bundle.js')); ?>"></script>
    <script src="<?php echo e(asset('vendor/swagger-ui/swagger-ui-standalone-preset.js')); ?>"></script>
    <script>
        window.addEventListener('DOMContentLoaded', function () {
            window.ui = SwaggerUIBundle({
                url: <?php echo json_encode($specUrl, 15, 512) ?>,
                dom_id: '#swagger-ui',
                deepLinking: true,
                persistAuthorization: true,
                presets: [
                    SwaggerUIBundle.presets.apis,
                    SwaggerUIStandalonePreset
                ],
                layout: 'StandaloneLayout'
            });
        });
    </script>
</body>
</html>

<?php /**PATH D:\laragon\www\belajar-laravel\resources\views/api/swagger.blade.php ENDPATH**/ ?>
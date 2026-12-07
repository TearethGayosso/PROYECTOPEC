<?php

/*
 * Netlify build helper: renders the app's GET routes to static HTML.
 *
 * Netlify serves static files and cannot execute PHP per request, so this
 * script boots Laravel once at build time, sends each page through the HTTP
 * kernel, and writes the responses to the publish directory together with the
 * files in public/ (favicon, robots.txt, Vite build output if present).
 *
 * Usage (from the Laravel project root): php scripts/netlify-prerender.php [outDir]
 */

$root = dirname(__DIR__);
$outDir = $argv[1] ?? $root.'/dist';

// No database, cache or persistent sessions exist at build time.
$env = [
    'APP_ENV' => 'production',
    'APP_DEBUG' => 'false',
    'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
    'APP_URL' => 'http://localhost',
    'SESSION_DRIVER' => 'array',
    'CACHE_STORE' => 'array',
    'QUEUE_CONNECTION' => 'sync',
    'LOG_CHANNEL' => 'stderr',
];
foreach ($env as $key => $value) {
    if (getenv($key) === false || ($key === 'APP_KEY' && getenv($key) === '')) {
        putenv("$key=$value");
        $_ENV[$key] = $_SERVER[$key] = $value;
    }
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);

// Copy static assets from public/, skipping server-only files.
$skip = ['index.php', '.htaccess', 'hot'];
$copy = function (string $src, string $dst) use (&$copy, $skip) {
    @mkdir($dst, 0755, true);
    foreach (scandir($src) as $item) {
        if ($item === '.' || $item === '..' || in_array($item, $skip, true)) {
            continue;
        }
        is_dir("$src/$item") ? $copy("$src/$item", "$dst/$item") : copy("$src/$item", "$dst/$item");
    }
};
if (is_dir($outDir)) {
    (new Illuminate\Filesystem\Filesystem)->deleteDirectory($outDir);
}
$copy($root.'/public', $outDir);

// Collect parameterless GET routes (skips the /up health check).
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$uris = [];
foreach ($app['router']->getRoutes() as $route) {
    if (in_array('GET', $route->methods(), true)
        && ! str_contains($route->uri(), '{')
        && $route->uri() !== 'up') {
        $uris[] = $route->uri();
    }
}

$failed = false;
foreach ($uris as $uri) {
    $path = $uri === '/' ? '/' : '/'.trim($uri, '/');
    $request = Illuminate\Http\Request::create('http://localhost'.$path, 'GET');
    $response = $kernel->handle($request);
    $status = $response->getStatusCode();

    if ($status !== 200) {
        fwrite(STDERR, "Failed to render $path (HTTP $status)\n");
        $failed = true;
    } else {
        // Make links generated with route()/url() relative to the deployed site.
        $html = str_replace(['http://localhost/', 'http://localhost'], ['/', '/'], $response->getContent());
        $file = $path === '/' ? "$outDir/index.html" : "$outDir$path/index.html";
        @mkdir(dirname($file), 0755, true);
        file_put_contents($file, $html);
        echo "Rendered $path -> ".substr($file, strlen($outDir))."\n";
    }

    $kernel->terminate($request, $response);
}

exit($failed ? 1 : 0);

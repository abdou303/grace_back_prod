<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

class CleanPdfUploads
{
    /**
     * Supprime les octets parasites avant la signature %PDF- (ex: \r\n en début de fichier).
     */
    public function handle(Request $request, Closure $next)
    {
        $files = $request->allFiles();

        array_walk_recursive($files, function ($file) {
            if (!$file instanceof UploadedFile || !$file->isValid()) {
                return;
            }

            $path = $file->getRealPath();
            $head = @file_get_contents($path, false, null, 0, 1024);
            if ($head === false) {
                return;
            }

            $pos = strpos($head, '%PDF-');
            if ($pos !== false && $pos > 0) {
                file_put_contents($path, substr(file_get_contents($path), $pos));
            }
        });

        return $next($request);
    }
}

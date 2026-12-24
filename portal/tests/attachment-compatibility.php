<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require __DIR__.'/../inc/helpers.php';
$png=base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+j1ioAAAAASUVORK5CYII=');
$legacy='20261224090000-0123456789-'.str_repeat('a',170).'.png';
if(portal_attachment_mime($png,$legacy)!=='image/png'){throw new RuntimeException('Legacy registered image name rejected');}
echo "PASS legacy long registered PNG filename (baseline-compatible).\n";

$cases=['image/jpeg'=>['og-slax.jpg','sample.jpg'],'image/png'=>['favicon-slax.png','sample.png'],'image/webp'=>['logo-slax-wordmark.webp','sample.webp']];
foreach($cases as $mime=>[$asset,$name]){$path=dirname(__DIR__,2).'/'.$asset;if(!is_file($path)){throw new RuntimeException('Run asset fixtures from full review checkout');}if(portal_attachment_mime(file_get_contents($path),$name)!==$mime){throw new RuntimeException('Existing image format rejected');}}
$gif=base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
if(portal_attachment_mime($gif,'sample.gif')!=='image/gif'){throw new RuntimeException('GIF rejected');}
echo "PASS existing JPEG/PNG/WebP assets and GIF fixture compatibility.\n";

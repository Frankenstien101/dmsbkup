<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

// Read JPEG EXIF orientation without requiring the optional PHP EXIF extension.
function mobileImageOrientation(string $bytes): int
{
    $length=strlen($bytes);
    if(substr($bytes,0,2)!=="\xFF\xD8") return 1;
    $offset=2;
    while($offset+4<=$length){
        if(ord($bytes[$offset])!==255) break;
        while($offset<$length && ord($bytes[$offset])===255)$offset++;
        if($offset>=$length)break;
        $marker=ord($bytes[$offset++]);
        if($marker===218 || $marker===217)break;
        if($marker===1 || ($marker>=208 && $marker<=215))continue;
        if($offset+2>$length)break;
        $size=unpack('n',substr($bytes,$offset,2))[1];
        if($size<2 || $offset+$size>$length)break;
        $start=$offset+2;$end=$offset+$size;$offset=$end;
        if($marker!==225 || substr($bytes,$start,6)!=="Exif\0\0")continue;
        $tiff=$start+6;$order=substr($bytes,$tiff,2);
        if($tiff+8>$end || !in_array($order,['II','MM'],true))continue;
        $read=static function(int $position,int $count)use($bytes,$tiff,$end,$order){
            if($position<$tiff || $position>$end-$count)return null;
            return unpack($count===2?($order==='II'?'v':'n'):($order==='II'?'V':'N'),substr($bytes,$position,$count))[1];
        };
        if($read($tiff+2,2)!==42)continue;
        $relative=$read($tiff+4,4);
        if($relative===null || $relative<8 || $relative>$end-$tiff-2)continue;
        $directory=$tiff+$relative;$entries=$read($directory,2);
        for($index=0;$index<$entries;$index++){
            $entry=$directory+2+$index*12;
            if($entry>$end-12)break;
            if($read($entry,2)!==274 || $read($entry+2,2)!==3 || $read($entry+4,4)!==1)continue;
            $orientation=$read($entry+8,2);
            if($orientation>=1 && $orientation<=8)return $orientation;
        }
    }
    return 1;
}

function mobileImageJpeg(string $bytes, int $maxSide, int $quality, bool $sharpen = true): string
{
    if (!function_exists('imagecreatefromstring')) throw new RuntimeException('Enable PHP GD for mobile photo processing.');
    $size = @getimagesizefromstring($bytes);
    if (!$size || $size[0] * $size[1] > 16000000) throw new InvalidArgumentException('Image dimensions exceed the processing limit.');
    $image = @imagecreatefromstring($bytes);
    if (!$image) throw new InvalidArgumentException('Image could not be decoded.');
    try {
        $orientation=mobileImageOrientation($bytes);
        if(in_array($orientation,[2,5,7],true))imageflip($image,IMG_FLIP_HORIZONTAL);
        if($orientation===4)imageflip($image,IMG_FLIP_VERTICAL);
        $angles=[3=>180,5=>90,6=>-90,7=>-90,8=>90];
        if(isset($angles[$orientation])){
            $rotated=imagerotate($image,$angles[$orientation],0);
            if(!$rotated)throw new RuntimeException('Image orientation correction failed.');
            imagedestroy($image);$image=$rotated;
        }
        $size=[imagesx($image),imagesy($image)];
        $scale = min(1, $maxSide / max($size[0], $size[1]));
        $output = imagecreatetruecolor(max(1,(int)round($size[0]*$scale)), max(1,(int)round($size[1]*$scale)));
        if (!$output) throw new RuntimeException('Image resize failed.');
        try {
            $white = imagecolorallocate($output,255,255,255);
            imagefill($output,0,0,$white);
            imagecopyresampled($output,$image,0,0,0,0,imagesx($output),imagesy($output),$size[0],$size[1]);
            // Mild edge sharpening, without inventing or enlarging image detail.
            if ($sharpen) imageconvolution($output,[[0,-1,0],[-1,20,-1],[0,-1,0]],16,0);
            ob_start();
            try {
                if (!imagejpeg($output,null,$quality)) throw new RuntimeException('JPEG conversion failed.');
                return (string)ob_get_contents();
            } finally { ob_end_clean(); }
        } finally { imagedestroy($output); }
    } finally { imagedestroy($image); }
}

function mobileImageUrl(?string $source): ?string
{
    if (!$source) return null;
    $encoded = rtrim(strtr(base64_encode($source),'+/','-_'),'=');
    $revision = date('Ymd');
    $signature = hash_hmac('sha256',$encoded.':'.$revision,dmsMobileSigningKey());
    $base = image_url('mobile dms/backend/api.php');
    return $base . '?action=store-image&source=' . rawurlencode($encoded) . '&signature=' . $signature . '&revision=' . $revision . '&size=640';
}

function mobileImageSource(string $source): string
{
    $url = parse_url($source);
    if (!empty($url['host'])) {
        $host = strtolower($url['host']);
        if (in_array($host,['firebasestorage.googleapis.com','images.stackbox.xyz'],true) && ($url['scheme'] ?? '')==='https') {
            $bytes = '';
            $request = curl_init($source);
            if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA')) {
                curl_setopt($request,CURLOPT_SSL_OPTIONS,CURLSSLOPT_NATIVE_CA);
            }
            curl_setopt_array($request,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>20,
                CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_WRITEFUNCTION=>static function($handle,$chunk) use (&$bytes) {
                    if (strlen($bytes)+strlen($chunk)>6000000) return 0;
                    $bytes.=$chunk; return strlen($chunk);
                }]);
            try {
                if (!curl_exec($request) || curl_getinfo($request,CURLINFO_HTTP_CODE)!==200) throw new RuntimeException('Store image source is unavailable.');
            } finally { curl_close($request); }
            return $bytes;
        }
        $publicBase = (string)(getenv('DMS_PUBLIC_BASE_URL') ?: ('https://'.($_SERVER['HTTP_HOST'] ?? 'dms.onebluesys.com')));
        $publicHost = strtolower((string)parse_url($publicBase,PHP_URL_HOST));
        if ($host !== $publicHost) throw new InvalidArgumentException('Unsupported image source.');
        $source = rawurldecode($url['path'] ?? '');
    }
    $root = realpath(dirname(__DIR__,2));
    $file = realpath($root . '/' . ltrim(str_replace('\\','/',$source),'/'));
    if (!$file || stripos(str_replace('\\','/',$file),str_replace('\\','/',$root).'/')!==0 ||
        !preg_match('/\.(?:jpg|jpeg|png|webp)$/i',$file) || filesize($file)>6000000) {
        throw new InvalidArgumentException('Invalid local image source.');
    }
    return (string)file_get_contents($file);
}

function mobileServeImage(): void
{
    $source = (string)($_GET['source'] ?? '');
    $signature = (string)($_GET['signature'] ?? '');
    $revision = (string)($_GET['revision'] ?? '');
    $side = (int)($_GET['size'] ?? 640);
    if (strlen($source)>6000 || !preg_match('/^[0-9]{8}$/D',$revision) || !in_array($side,[240,640],true) ||
        !hash_equals(hash_hmac('sha256',$source.':'.$revision,dmsMobileSigningKey()),$signature)) {
        http_response_code(403); exit;
    }
    $decoded = base64_decode(strtr($source,'-_','+/'),true);
    if ($decoded === false) { http_response_code(400); exit; }
    try {
        $directory = dirname(__DIR__).'/store-images/cache';
        if (!is_dir($directory) && !mkdir($directory,0755,true) && !is_dir($directory)) throw new RuntimeException('Image cache is unavailable.');
        $file = $directory.'/'.hash('sha256',$source.':'.$side.':upright-v1').'.jpg';
        if (!is_file($file) || filemtime($file)<time()-86400) {
            $bytes = mobileImageJpeg(mobileImageSource($decoded),$side,$side===240?58:65);
            $temporary = tempnam($directory,'photo-');
            if ($temporary===false) throw new RuntimeException('Image cache is not writable.');
            try {
                if (file_put_contents($temporary,$bytes,LOCK_EX)!==strlen($bytes) || !rename($temporary,$file)) throw new RuntimeException('Unable to cache image.');
            } finally { if (is_file($temporary)) unlink($temporary); }
        }
        header('Content-Type: image/jpeg');
        header('Cache-Control: private, max-age=86400');
        header('X-Content-Type-Options: nosniff');
        header('Content-Length: '.filesize($file));
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') readfile($file);
    } catch (Throwable $error) {
        dmsMobileLogError($error);
        http_response_code(404);
    }
    exit;
}

<?php
declare(strict_types=1);
// CLI only. Syntax and rendering checks; no Graph, mail or mutation.
if(PHP_SAPI!=='cli')exit(1);
$root=dirname(__DIR__);
$files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS));
$count=0;
foreach($files as $file){
    if(!$file->isFile()||$file->getExtension()!=='php'||!preg_match('~^'.preg_quote($root,'~').'/(app|bin|public)/~',$file->getPathname()))continue;
    passthru(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($file->getPathname()),$status);
    if($status!==0)exit($status);
    $count++;
}
echo "PHP-Syntax: $count Dateien\n";
passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/verify_ui.php'),$status);
exit($status);

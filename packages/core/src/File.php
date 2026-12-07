<?php
declare(strict_types=1);

namespace NeoFramework\Core;

use finfo;
use NeoFramework\Core\Enums\FileStorageDisk;

class File extends \SplFileObject
{
    public function getMimeType():string
    {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $path = $this->getRealPath();
        if ($path === false) {
            return 'application/octet-stream';
        }

        $mime = $finfo->file($path);

        return is_string($mime) ? $mime : 'application/octet-stream';
    }

    public function save(?string $name = null,string $folder = "public/assets",FileStorageDisk $disk = FileStorageDisk::LOCAL):bool
    {
        $fileStorage = new FileStorage($disk,$folder);

        if($name === null){
            $name = Support\Id::randomHex(8);
        }

        return $fileStorage->saveFromString($name,$this->toString());
    }

    public function toString():string
    {
        return file_get_contents($this->getRealPath()) ?: "";
    }

    public function toArray():array
    {
        return json_decode($this->toString(),true) ?: [];
    }
}

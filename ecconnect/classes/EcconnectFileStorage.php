<?php
/** Binary files use random server-side names; callers cannot choose paths or fetch URLs. */
class EcconnectFileStorage
{
    public static function path($name){
        if(!is_string($name)||preg_match('/^[a-f0-9]{40}$/D',$name)!==1)throw new InvalidArgumentException('invalid_storage_name');
        $root=realpath(_PS_DOWNLOAD_DIR_);if($root===false||!is_dir($root))throw new RuntimeException('download_directory_unavailable');
        $path=$root.DIRECTORY_SEPARATOR.$name;if(is_link($path))throw new RuntimeException('invalid_storage_link');return $path;
    }
    public static function preflight($entity,$o,&$extra,&$mask,$op){
        $label=$entity==='attachments'?'file_name':'display_filename';$file=$entity==='attachments'?'file':'filename';
        $name=(string)$o->$label;
        if($name===''||strlen($name)>255||preg_match('/[\x00-\x1f\x7f\\\\\/:<>"|?*]/',$name))throw new InvalidArgumentException('invalid_file_name');
        if(isset($extra['data_base64'])){
            $bytes=base64_decode($extra['data_base64'],true);if($bytes===false||strlen($bytes)<1||strlen($bytes)>5242880||base64_encode($bytes)!==$extra['data_base64'])throw new InvalidArgumentException('invalid_file_data');
            $extra['file_bytes']=$bytes;$extra['new_file']=bin2hex(random_bytes(20));self::path($extra['new_file']);
            $extra['old_file']=$op==='update'?(string)$o->$file:null;
            $o->$file=$extra['new_file'];$mask[$file]=true;
            if($entity==='attachments'){
                $o->file_size=strlen($bytes);$o->mime='application/octet-stream';
                if(class_exists('finfo')){$f=new finfo(FILEINFO_MIME_TYPE);$mime=$f->buffer($bytes);if(is_string($mime)&&in_array($mime,array('application/pdf','application/zip','application/gzip','text/plain','image/jpeg','image/png','image/webp'),true))$o->mime=$mime;}
                $mask['file_size']=true;$mask['mime']=true;
            }
        }elseif($op==='create')throw new InvalidArgumentException('file_data_required');
        else self::path((string)$o->$file);
    }
    public static function cleanup($name){
        if(!$name)return;$path=self::path($name);
        $count=Db::getInstance()->getValue('SELECT (SELECT COUNT(*) FROM `'.bqSQL(_DB_PREFIX_.'attachment').'` WHERE file=\''.$name.'\')+(SELECT COUNT(*) FROM `'.bqSQL(_DB_PREFIX_.'product_download').'` WHERE filename=\''.$name.'\')');
        if(!is_numeric($count)||(int)$count<0)throw new RuntimeException('file_cleanup_unknown');
        if((int)$count===0&&is_file($path)&&!unlink($path))throw new RuntimeException('file_cleanup_failed');
    }
    public static function write($entity,$o,$extra){
        if(!isset($extra['file_bytes']))return false;
        $path=self::path($extra['new_file']);$handle=fopen($path,'xb');if($handle===false)throw new RuntimeException('file_write_failed');
        try{$offset=0;$bytes=$extra['file_bytes'];while($offset<strlen($bytes)){$n=fwrite($handle,substr($bytes,$offset));if($n===false||$n===0)throw new RuntimeException('file_write_failed');$offset+=$n;}if(!fflush($handle))throw new RuntimeException('file_write_failed');if(!chmod($path,0640))throw new RuntimeException('file_permissions_failed');}
        catch(Throwable $e){fclose($handle);unlink($path);throw $e;}
        fclose($handle);return true;
    }
}

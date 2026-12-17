<?php
declare(strict_types=1);
if (!extension_loaded('sodium')) { fwrite(STDERR,"The sodium extension is required.\n"); exit(2); }
$mode=$argv[1]??''; $pass=getenv('BACKUP_PASSPHRASE')?:''; if(strlen($pass)<20){fwrite(STDERR,"Set BACKUP_PASSPHRASE to at least 20 characters.\n");exit(2);}
const MAGIC="MYVAULT1";
$derive=static fn(string $salt):string=>sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES,$pass,$salt,SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE,SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE,SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
$readExact=static function($stream,int $length):string{$data='';while(strlen($data)<$length&&!feof($stream)){$part=fread($stream,$length-strlen($data));if($part===false)throw new RuntimeException('Read failed');$data.=$part;}if(strlen($data)!==$length)throw new RuntimeException('Truncated backup.');return $data;};
try {
 if($mode==='encrypt'){
  $salt=random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);[$state,$header]=sodium_crypto_secretstream_xchacha20poly1305_init_push($derive($salt)); fwrite(STDOUT,MAGIC.$salt.$header);
  while(true){$plain=fread(STDIN,65536);if($plain===false)throw new RuntimeException('Input read failed');$final=feof(STDIN);$cipher=sodium_crypto_secretstream_xchacha20poly1305_push($state,$plain,'', $final?SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL:SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE);fwrite(STDOUT,pack('N',strlen($cipher)).$cipher);if($final)break;}
 }elseif($mode==='decrypt'){
  if($readExact(STDIN,strlen(MAGIC))!==MAGIC)throw new RuntimeException('Unknown backup format.');$salt=$readExact(STDIN,SODIUM_CRYPTO_PWHASH_SALTBYTES);$header=$readExact(STDIN,SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);$state=sodium_crypto_secretstream_xchacha20poly1305_init_pull($header,$derive($salt));$finished=false;
  while(!feof(STDIN)){$lengthBytes=fread(STDIN,4);if($lengthBytes===false)throw new RuntimeException('Input read failed');if($lengthBytes==='')break;if(strlen($lengthBytes)!==4)throw new RuntimeException('Truncated frame.');$length=unpack('Nlength',$lengthBytes)['length'];if($length<1||$length>65580)throw new RuntimeException('Invalid frame length.');$cipher=$readExact(STDIN,$length);$pulled=sodium_crypto_secretstream_xchacha20poly1305_pull($state,$cipher);if($pulled===false)throw new RuntimeException('Backup authentication failed.');[$plain,$tag]=$pulled;fwrite(STDOUT,$plain);if($tag===SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL)$finished=true;}
  if(!$finished)throw new RuntimeException('Backup has no authenticated final frame.');
 }else{fwrite(STDERR,"Usage: backup-crypto.php encrypt|decrypt < input > output\n");exit(2);}
} catch(Throwable $e){fwrite(STDERR,$e->getMessage()."\n");exit(1);}

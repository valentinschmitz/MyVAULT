<?php
declare(strict_types=1);
namespace App\Service;
final class TwoFactorService
{
    public function __construct(private string $appSecret) {}
    public function newSecret(): string { return $this->base32Encode(random_bytes(20)); }
    public function provisioningUri(string $email,string $secret): string { $issuer='MyVAULT'; return 'otpauth://totp/'.rawurlencode($issuer.':'.$email).'?secret='.$secret.'&issuer='.rawurlencode($issuer).'&algorithm=SHA1&digits=6&period=30'; }
    public function encrypt(string $secret): string { $nonce=random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES); $key=$this->key(); return base64_encode($nonce.sodium_crypto_secretbox($secret,$nonce,$key)); }
    public function decrypt(string $payload): string { $raw=base64_decode($payload,true); if($raw===false||strlen($raw)<=SODIUM_CRYPTO_SECRETBOX_NONCEBYTES)throw new \RuntimeException('Invalid encrypted TOTP secret.'); $nonce=substr($raw,0,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES); $plain=sodium_crypto_secretbox_open(substr($raw,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),$nonce,$this->key()); if($plain===false)throw new \RuntimeException('TOTP secret cannot be decrypted; verify APP_SECRET.'); return $plain; }
    public function matchingStep(string $secret,string $code,?int $lastStep=null,?int $time=null): ?int
    {
        $code=preg_replace('/\s+/','',$code)??''; if(!preg_match('/^\d{6}$/D',$code))return null; $current=intdiv($time??time(),30);
        foreach([$current-1,$current,$current+1] as $step){if($step<=($lastStep??-1))continue;$binary=$this->base32Decode($secret);$counter=pack('N2',intdiv($step,4294967296),$step%4294967296);$hash=hash_hmac('sha1',$counter,$binary,true);$offset=ord($hash[19])&0x0f;$value=((ord($hash[$offset])&0x7f)<<24)|((ord($hash[$offset+1])&0xff)<<16)|((ord($hash[$offset+2])&0xff)<<8)|(ord($hash[$offset+3])&0xff);if(hash_equals(str_pad((string)($value%1000000),6,'0',STR_PAD_LEFT),$code))return $step;}
        return null;
    }
    /** @return array{plain:list<string>,hashes:list<string>} */
    public function newRecoveryCodes(): array { $plain=[];$hashes=[];for($i=0;$i<10;$i++){$code=strtoupper(rtrim(strtr(base64_encode(random_bytes(12)),'+/','AZ'),'='));$plain[]=substr($code,0,4).'-'.substr($code,4,4).'-'.substr($code,8,4).'-'.substr($code,12,4);$hashes[]=$this->recoveryHash($code);}return ['plain'=>$plain,'hashes'=>$hashes]; }
    public function recoveryIndex(string $code,array $hashes): ?int { $normalized=strtoupper(preg_replace('/[^a-zA-Z0-9]/','',$code)??''); if(strlen($normalized)!==16)return null;$candidate=$this->recoveryHash($normalized);foreach($hashes as $index=>$hash)if(is_string($hash)&&hash_equals($hash,$candidate))return $index;return null; }
    private function recoveryHash(string $code): string { return hash_hmac('sha256',strtoupper($code),$this->appSecret); }
    private function key(): string { return sodium_crypto_generichash($this->appSecret,'MyVAULT TOTP encryption',SODIUM_CRYPTO_SECRETBOX_KEYBYTES); }
    private function base32Encode(string $data): string { $alphabet='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';$bits='';foreach(str_split($data) as $byte)$bits.=str_pad(decbin(ord($byte)),8,'0',STR_PAD_LEFT);$out='';foreach(str_split($bits,5) as $chunk)$out.=$alphabet[bindec(str_pad($chunk,5,'0'))];return $out; }
    private function base32Decode(string $data): string { $alphabet='ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';$bits='';foreach(str_split(strtoupper(rtrim($data,'='))) as $c){$p=strpos($alphabet,$c);if($p===false)throw new \InvalidArgumentException('Malformed TOTP secret.');$bits.=str_pad(decbin($p),5,'0',STR_PAD_LEFT);} $out='';foreach(str_split($bits,8) as $byte)if(strlen($byte)===8)$out.=chr(bindec($byte));return $out; }
}

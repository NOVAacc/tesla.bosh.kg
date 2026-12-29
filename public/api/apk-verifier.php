<?php
declare(strict_types=1);

// Release profile: one v2 signer, RSA PKCS#1 SHA-256.
function apk_check(bool $ok): void {
    if (!$ok) throw new InvalidArgumentException('Нужен целый APK Bosh Charge с подписью релиза v2 (RSA SHA-256).');
}
function apk_num(string $s, int $at, string $format='V'): int {
    apk_check($at >= 0 && $at + ['V'=>4,'v'=>2,'P'=>8][$format] <= strlen($s));
    return unpack($format, $s, $at)[1];
}
function apk_take(string &$s, int $size): string {
    apk_check($size>=0 && strlen($s)>=$size);
    $part=substr($s,0,$size);
    $s=substr($s,$size);
    return $part;
}
function apk_field(string &$s): string {
    $len=apk_num(apk_take($s,4),0);
    return apk_take($s,$len);
}
function apk_one(string $s): string {
    $value=apk_field($s);
    apk_check($s==='');
    return $value;
}
function apk_verify(string $path): void {
    $fp=fopen($path,'rb');
    $length=filesize($path);
    apk_check($length>128 && fseek($fp,-22,SEEK_END)===0);
    $end=fread($fp,22);
    $cd=apk_num($end,16);
    apk_check(substr($end,0,4)==="PK\x05\x06" && substr($end,-2)==="\0\0"
        && $cd+apk_num($end,12)===$length-22 && $cd>32);
    fseek($fp,$cd-24);
    $footer=fread($fp,24);
    $size=apk_num($footer,0,'P');
    apk_check(substr($footer,8)==='APK Sig Block 42' && $size>24 && $size<=1048576 && $size+8<$cd);
    $start=$cd-$size-8;
    fseek($fp,$start);
    apk_check(apk_num(fread($fp,8),0,'P')===$size);
    $blocks=fread($fp,$size-24);
    $v2=null;
    while ($blocks!=='') {
        $blockSize=apk_num(apk_take($blocks,8),0,'P');
        $block=apk_take($blocks,$blockSize);
        $id=apk_num(apk_take($block,4),0);
        if (in_array($id,[0x42726577,0x504b4453],true)) continue; // padding or SDK dependencies
        apk_check($id===0x7109871a && $v2===null);
        $v2=apk_one(apk_one($block));
    }
    apk_check(is_string($v2));
    $signed=apk_field($v2);
    $sig=apk_one(apk_field($v2));
    $pub=apk_one($v2);
    $payload=$signed;
    $digest=apk_one(apk_field($payload));
    $cert=apk_one(apk_field($payload));
    apk_check(hash('sha256',$cert)==='8eb84b51ae0c2043b5adae13ef5aed728a8c9c7241cb31bbcbf9049f63a687e0');
    $key=openssl_pkey_get_public("-----BEGIN CERTIFICATE-----\n".chunk_split(base64_encode($cert),64,"\n")."-----END CERTIFICATE-----\n");
    apk_check($key!==false && openssl_pkey_get_details($key)['key']==="-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($pub),64,"\n")."-----END PUBLIC KEY-----\n");
    apk_check(apk_num(apk_take($sig,4),0)===0x103 && apk_num(apk_take($digest,4),0)===0x103);
    apk_check(openssl_verify($signed,apk_one($sig),$key,OPENSSL_ALGO_SHA256)===1);
    $hashes='';
    foreach ([[0,$start],[$cd,$length-22-$cd]] as [$offset,$left]) {
        fseek($fp,$offset);
        while ($left>0) {
            $n=min(1048576,$left);
            $chunk=fread($fp,$n);
            apk_check(strlen($chunk)===$n);
            $hashes.=hash('sha256',"\xa5".pack('V',$n).$chunk,true);
            $left-=$n;
        }
    }
    fclose($fp);
    $hashes.=hash('sha256',"\xa5".pack('V',22).substr_replace($end,pack('V',$start),16,4),true);
    apk_check(hash_equals(apk_one($digest),hash('sha256',"\x5a".pack('V',intdiv(strlen($hashes),32)).$hashes,true)));
}

// Read the binary XML root attributes only, after authentication.
function apk_info(string $path): array {
    apk_verify($path);
    $zip=new ZipArchive();
    apk_check($zip->open($path)===true);
    $xml=$zip->getFromName('AndroidManifest.xml',1048576);
    $zip->close();
    apk_check(is_string($xml) && apk_num($xml,0,'v')===3);
    for ($i=8;$i<strlen($xml);$i+=$size) {
        $size=apk_num($xml,$i+4);
        apk_check($size>=8 && $i+$size<=strlen($xml));
        $type=apk_num($xml,$i,'v');
        if ($type===1) {
            $str=static function(int $idx) use ($xml,$i): string {
                apk_check($idx<apk_num($xml,$i+8));
                $p=$i+apk_num($xml,$i+20)+apk_num($xml,$i+28+4*$idx);
                if (apk_num($xml,$i+16)&256) {
                    $p+=ord($xml[$p])&128 ? 2 : 1;
                    $n=ord($xml[$p++]);
                    if ($n&128) $n=(($n&127)<<8)+ord($xml[$p++]);
                    return substr($xml,$p,$n);
                }
                return mb_convert_encoding(substr($xml,$p+2,2*apk_num($xml,$p,'v')),'UTF-8','UTF-16LE');
            };
        }
        if ($type!==0x102) continue;
        apk_check(isset($str) && $str(apk_num($xml,$i+20))==='manifest');
        $attrs=[];
        $at=$i+16+apk_num($xml,$i+24,'v');
        apk_check(apk_num($xml,$i+26,'v')===20);
        for ($j=0;$j<apk_num($xml,$i+28,'v');$j++,$at+=20) {
            $name=$str(apk_num($xml,$at+4));
            $value=apk_num($xml,$at+16);
            $attrs[$name]=ord($xml[$at+15])===3 ? $str($value) : $value;
        }
        if (($attrs['package']??'')!=='kg.bosh.tesla') throw new InvalidArgumentException('Ожидается пакет kg.bosh.tesla.');
        apk_check(is_int($attrs['versionCode']??null) && $attrs['versionCode']>0 && is_string($attrs['versionName']??null));
        return ['version'=>$attrs['versionName'],'code'=>$attrs['versionCode']];
    }
    throw new InvalidArgumentException('Нет манифеста Android.');
}

<?php
declare(strict_types=1);
namespace App\Service;
/** Exact decimal parsing and formatting for values stored as DECIMAL(12,2). */
final class Money
{
    public static function parse(mixed $value): ?int
    {
        if ($value===null || $value==='') return null;
        $amount=(string)$value;
        if (!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D',$amount)) return null;
        [$whole,$fraction]=array_pad(explode('.',$amount,2),2,'');
        return ((int)$whole*100)+(int)str_pad($fraction,2,'0');
    }
    public static function format(int $cents): string
    {
        if ($cents<0) throw new \InvalidArgumentException('Money cannot be negative.');
        return intdiv($cents,100).'.'.str_pad((string)($cents%100),2,'0',STR_PAD_LEFT);
    }
    public static function formatSigned(int $cents): string
    {
        $sign=$cents<0?'-':'';$absolute=abs($cents);return $sign.intdiv($absolute,100).'.'.str_pad((string)($absolute%100),2,'0',STR_PAD_LEFT);
    }
}

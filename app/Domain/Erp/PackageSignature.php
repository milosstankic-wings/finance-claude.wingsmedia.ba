<?php

namespace App\Domain\Erp;

use App\Models\ErpSource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;

/**
 * HMAC potpis paketa: tajna po izvoru (šifrovana u bazi), jednokratni nonce, vremenski prozor.
 */
class PackageSignature
{
    public function sign(string $secret, string $body): string
    {
        return hash_hmac('sha256', $body, $secret);
    }

    public function verify(ErpSource $source, string $body, ?string $signature, ?string $nonce, ?string $timestamp): ?string
    {
        $secret = $this->secretFor($source);
        if ($secret === null) {
            return 'Izvor nema podešenu tajnu.';
        }
        if (! $signature || ! $nonce || ! $timestamp) {
            return 'Nedostaje potpis, nonce ili vrijeme.';
        }
        try {
            $ts = Carbon::parse($timestamp);
        } catch (\Throwable) {
            return 'Neispravno vrijeme.';
        }
        if (abs(now()->diffInSeconds($ts, false)) > PackageFormat::MAX_SKEW_SECONDS) {
            return 'Vrijeme zahtjeva je van dozvoljenog prozora.';
        }
        if (! hash_equals($this->sign($secret, $timestamp."\n".$nonce."\n".$body), $signature)) {
            return 'Potpis ne odgovara.';
        }
        $nonceKey = 'erp:nonce:'.$source->id.':'.$nonce;
        if (! Cache::add($nonceKey, 1, PackageFormat::MAX_SKEW_SECONDS * 2)) {
            return 'Nonce je već iskorišćen.';
        }

        return null;
    }

    public function secretFor(ErpSource $source): ?string
    {
        if (! $source->config_encrypted) {
            return null;
        }
        $config = json_decode(Crypt::decryptString($source->config_encrypted), true);

        return $config['secret'] ?? null;
    }

    public static function storeConfig(ErpSource $source, array $config): void
    {
        $source->config_encrypted = Crypt::encryptString(json_encode($config));
        $source->save();
    }
}

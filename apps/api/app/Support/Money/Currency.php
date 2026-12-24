<?php

namespace App\Support\Money;

use InvalidArgumentException;

/** An ISO 4217 currency and the number of decimal places in its minor unit. */
final readonly class Currency
{
    private const ZERO_DECIMALS = 'BIF CLP DJF GNF ISK JPY KMF KRW PYG RWF UGX VND VUV XAF XOF XPF';

    private const THREE_DECIMALS = 'BHD IQD JOD KWD LYD OMR TND';

    private const TWO_DECIMALS = 'AED AFN ALL AMD AOA ARS AUD AWG AZN BAM BBD BDT BMD BND BOB BRL BSD BTN BWP BYN BZD '
        .'CAD CDF CHF CNY COP CRC CUP CVE CZK DKK DOP DZD EGP ERN ETB EUR FJD FKP GBP GEL GHS GIP GMD GTQ GYD HKD HNL '
        .'HTG HUF IDR ILS INR IRR JMD KES KGS KHR KPW KYD KZT LAK LBP LKR LRD LSL MAD MDL MGA MKD MMK MNT MOP MRU MUR '
        .'MVR MWK MXN MYR MZN NAD NGN NIO NOK NPR NZD PAB PEN PGK PHP PKR PLN QAR RON RSD RUB SAR SBD SCR SDG SEK SGD '
        .'SHP SLE SOS SRD SSP STN SYP SZL THB TJS TMT TOP TRY TTD TWD TZS UAH USD UYU UZS VES WST XCD XCG YER ZAR ZMW ZWG';

    private function __construct(public string $code, public int $exponent) {}

    public static function of(string $code): self
    {
        foreach ([0 => self::ZERO_DECIMALS, 2 => self::TWO_DECIMALS, 3 => self::THREE_DECIMALS] as $exponent => $list) {
            if (in_array($code, explode(' ', $list), true)) {
                return new self($code, $exponent);
            }
        }

        throw new InvalidArgumentException("Unsupported currency code: {$code}");
    }

    public function equals(self $other): bool
    {
        return $this->code === $other->code;
    }
}

<?php
class CurrencyConverter
{
    public static function convert($amount, $fromCurrencyId, $toCurrencyId)
    {
        if ($fromCurrencyId == $toCurrencyId) {
            return $amount;
        }

        $db = Database::getInstance();

        $fromRate = $db->fetch(
            "SELECT RateToUSD FROM ExchangeRates WHERE CurrencyID = ? ORDER BY EffectiveDateTime DESC LIMIT 1",
            [$fromCurrencyId]
        );

        $toRate = $db->fetch(
            "SELECT RateToUSD FROM ExchangeRates WHERE CurrencyID = ? ORDER BY EffectiveDateTime DESC LIMIT 1",
            [$toCurrencyId]
        );

        if (!$fromRate || !$toRate) {
            return $amount;
        }

        $amountInUSD = $amount / $fromRate['RateToUSD'];
        return round($amountInUSD * $toRate['RateToUSD'], 2);
    }

    public static function getLatestRate($currencyId)
    {
        $db = Database::getInstance();
        $rate = $db->fetch(
            "SELECT RateToUSD, EffectiveDateTime FROM ExchangeRates WHERE CurrencyID = ? ORDER BY EffectiveDateTime DESC LIMIT 1",
            [$currencyId]
        );
        return $rate ? $rate['RateToUSD'] : 1;
    }

    public static function toUSD($amount, $fromCurrencyId)
    {
        return self::convert($amount, $fromCurrencyId, 1);
    }

    public static function formatMoney($amount, $currencyCode = 'USD')
    {
        $symbols = [
            'USD' => '$',
            'SYP' => 'ل.س',
            'TRY' => '₺',
        ];

        $symbol = $symbols[$currencyCode] ?? '$';

        if ($currencyCode === 'SYP') {
            return number_format($amount, 0) . ' ' . $symbol;
        }

        return $symbol . ' ' . number_format($amount, 2);
    }
}

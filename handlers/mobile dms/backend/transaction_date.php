<?php
declare(strict_types=1);

function mobileTransactionDate(array $body): string
{
    $date = (string) ($body['transactionDate'] ?? date('Y-m-d'));
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$parsed || $parsed->format('Y-m-d') !== $date || $date > date('Y-m-d')) {
        throw new InvalidArgumentException('Invalid mobile transaction date.');
    }
    return $date;
}

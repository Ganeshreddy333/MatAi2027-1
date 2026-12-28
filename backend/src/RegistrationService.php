<?php

declare(strict_types=1);

namespace MatAi;

use DomainException;

final class RegistrationService
{
    private const REQUIRED = ['fullName', 'email', 'period', 'institution', 'country'];
    private const PERIODS = ['Early Bird', 'Mid-Term', 'On-Spot'];
    public const TAX_RATE_BASIS_POINTS = 500;
    private const ITEMS = [
        ['qty_speaker', 'Speaker Registration', 'Speaker'],
        ['qty_delegate', 'Delegate Registration', 'Delegate'],
        ['qty_poster', 'Poster Presentation', 'Poster'],
        ['qty_student', 'Student Registration', 'Student'],
        ['qty_virtual', 'Virtual Registration', 'Virtual'],
        ['qty_ex_standard', 'Exhibitor', 'exhibition_standard'],
        ['qty_ex_premium', 'Premium Exhibition Booth (3 x 3 m)', 'exhibition_premium'],
        ['qty_sp_diamond', 'Diamond Sponsor', 'sponsor_diamond'],
        ['qty_sp_platinum', 'Platinum Sponsor', 'sponsor_platinum'],
        ['qty_sp_gold', 'Gold Sponsor', 'sponsor_gold'],
        ['qty_sp_silver', 'Silver Sponsor', 'sponsor_silver'],
        ['qty_sp_bronze', 'Bronze / Supporting Sponsor', 'sponsor_bronze'],
        ['qty_ss_reception', 'Conference Reception Sponsor', 'sponsor_reception'],
        ['qty_ss_kit', 'Conference Kit Sponsor', 'sponsor_kit'],
        ['qty_ss_lanyard', 'Lanyard & Badge Sponsor', 'sponsor_lanyard'],
        ['qty_ss_awards', 'Awards & Young Researcher Sponsor', 'sponsor_awards'],
        ['qty_ss_insert', 'Delegate Kit Insert', 'sponsor_insert'],
        ['qty_social', 'Social & Networking Event', 'addon_social'],
        ['qty_accompanying', 'Accompanying Person', 'addon_accompanying'],
        ['qty_accom_single', 'Accommodation — Single Occupancy', 'addon_accommodation_single'],
        ['qty_accom_double', 'Accommodation — Double Occupancy', 'addon_accommodation_double'],
    ];

    public function __construct(private readonly Store $store)
    {
    }

    public function prepare(array $input): array
    {
        $data = $this->sanitize($input);
        foreach (self::REQUIRED as $field) {
            if (!isset($data[$field]) || trim((string) $data[$field]) === '') {
                throw new DomainException('Missing required field: ' . $field);
            }
        }
        if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            throw new DomainException('Invalid email address.');
        }
        if (!in_array($data['terms'] ?? null, [true, 'on', 'true', '1', 1], true)
            || !in_array($data['privacy'] ?? null, [true, 'on', 'true', '1', 1], true)) {
            throw new DomainException('You must accept the registration terms and privacy policy.');
        }
        $gateway = (string) ($data['paymentGateway'] ?? '');
        if (!in_array($gateway, ['Stripe / Card Payment', 'PayPal', 'Razorpay', 'Bank Transfer'], true)) {
            throw new DomainException('Select a valid payment method.');
        }
        $currency = CurrencyPolicy::selection($data);
        $transactionCurrency = $currency['transactionCurrency'];
        $preferredCurrency = $currency['preferredCurrency'];

        $content = $this->withDefaults($this->store->content());
        $period = null;
        $items = [];
        $grossCents = 0;
        $participantCount = 0;
        foreach (self::ITEMS as [$field, $label, $priceKey]) {
            // Accommodation is calculated only from the dedicated booking controls below.
            if (in_array($priceKey, ['addon_accommodation_single', 'addon_accommodation_double'], true)) {
                continue;
            }
            $raw = (string) ($data[$field] ?? '0');
            if (!preg_match('/^\d{1,3}$/', $raw) || (int) $raw > 100) {
                throw new DomainException('Invalid quantity for ' . $label . '.');
            }
            $quantity = (int) $raw;
            if ($quantity === 0) {
                continue;
            }
            $category = in_array($priceKey, ['Speaker', 'Delegate', 'Poster', 'Student', 'Virtual'], true)
                ? $priceKey
                : null;
            $itemPeriod = $category !== null
                ? $this->effectivePeriod($content['registrationPeriods'] ?? [], $category)
                : null;
            if ($category !== null && $itemPeriod === null) {
                throw new DomainException('Registration has closed for ' . $label . '.');
            }
            if ($itemPeriod !== null && $period === null) {
                $period = $itemPeriod;
            }
            $price = $category !== null
                ? ($content['fees'][$itemPeriod][$category] ?? null)
                : ($content['registrationPricing']['fixedItems'][$priceKey] ?? null);
            $unitCents = $this->moneyToMinorUnits($price);
            if ($unitCents === null || $unitCents > 100000000) {
                throw new DomainException('The configured price for ' . $label . ' is invalid.');
            }
            $grossCents += $unitCents * $quantity;
            if ($category !== null) {
                $participantCount += $quantity;
            }
            $items[] = ['name' => $label, 'category' => $category ?? '', 'quantity' => $quantity, 'unitCents' => $unitCents];
        }
        if ($participantCount < 1 || $grossCents > 99999999) {
            throw new DomainException('Select at least one participant registration category with a valid total.');
        }
        $period ??= $this->effectivePeriod($content['registrationPeriods'] ?? []);

        $accommodation = $this->arrayValue($content['accommodation'] ?? null);
        $type = (string) ($data['accommodationType'] ?? '');
        if ($type !== '') {
            if (!in_array($type, ['single', 'double'], true) || ($accommodation['enabled'] ?? false) !== true) {
                throw new DomainException('Accommodation is not available.');
            }
            $nights = filter_var($data['accommodationNights'] ?? null, FILTER_VALIDATE_INT);
            $maxNights = filter_var($accommodation['maxNights'] ?? 5, FILTER_VALIDATE_INT);
            $maxNights = $maxNights !== false && $maxNights >= 1 && $maxNights <= 100 ? $maxNights : 5;
            if ($nights === false || $nights < 1 || $nights > $maxNights) {
                throw new DomainException('Accommodation must be booked for one to ' . $maxNights . ' nights.');
            }
            $fixedItems = $content['registrationPricing']['fixedItems'] ?? [];
            $occupancyPriceKey = 'addon_accommodation_' . $type;
            $price = is_array($fixedItems) && array_key_exists($occupancyPriceKey, $fixedItems)
                ? $fixedItems[$occupancyPriceKey]
                : ($accommodation['pricePerNight'] ?? null);
            $unitCents = $this->moneyToMinorUnits($price);
            if ($unitCents === null) {
                throw new DomainException('The configured accommodation price is invalid.');
            }
            $checkIn = (string) ($data['checkInDate'] ?? '');
            $checkInDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $checkIn);
            $dateErrors = \DateTimeImmutable::getLastErrors();
            if ($checkInDate === false || $checkInDate->format('Y-m-d') !== $checkIn
                || ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0))) {
                throw new DomainException('Select a valid accommodation check-in date.');
            }
            $checkOutDate = $checkInDate->modify('+' . $nights . ' days');
            $availableFrom = (string) ($accommodation['availableFrom'] ?? '');
            $availableUntil = (string) ($accommodation['availableUntil'] ?? '');
            if (($availableFrom !== '' && $checkIn < $availableFrom) || ($availableUntil !== '' && $checkIn > $availableUntil)) {
                throw new DomainException('The selected accommodation date is unavailable.');
            }
            $grossCents += $unitCents * $nights;
            $items[] = ['name' => 'Accommodation — ' . ucfirst($type) . ' occupancy', 'category' => '', 'quantity' => $nights, 'unitCents' => $unitCents];
            $data['accommodationNights'] = $nights;
            $data['checkOutDate'] = $checkOutDate->format('Y-m-d');
        }

        $discountCents = 0;
        $couponCode = strtoupper(trim((string) ($data['couponCode'] ?? '')));
        if ($couponCode !== '') {
            $coupon = null;
            foreach ($content['coupons'] as $candidate) {
                if (is_array($candidate) && ($candidate['enabled'] ?? true) !== false
                    && strtoupper(trim((string) ($candidate['code'] ?? ''))) === $couponCode) {
                    $coupon = $candidate;
                    break;
                }
            }
            if ($coupon === null) {
                throw new DomainException('The coupon code is invalid or expired.');
            }
            $expiresAt = (string) ($coupon['validUntil'] ?? '');
            $maxUses = filter_var($coupon['maxUses'] ?? null, FILTER_VALIDATE_INT);
            if (($expiresAt !== '' && strtotime($expiresAt) < time())
                || ($maxUses !== false && $maxUses > 0 && $this->couponUses($couponCode) >= $maxUses)) {
                throw new DomainException('The coupon code is invalid or expired.');
            }
            $type = strtolower((string) ($coupon['discountType'] ?? 'percentage'));
            if ($type === 'fixed') {
                $fixedCents = $this->moneyToMinorUnits($coupon['fixedAmount'] ?? null);
                if ($fixedCents === null || $fixedCents <= 0) {
                    throw new DomainException('The coupon code is invalid or expired.');
                }
                $discountCents = min($grossCents, $fixedCents);
            } else {
                $percentBasisPoints = $this->percentToBasisPoints(
                    $coupon['discountPercentage'] ?? $coupon['percent'] ?? null
                );
                if ($percentBasisPoints === null || $percentBasisPoints <= 0 || $percentBasisPoints > 10000) {
                    throw new DomainException('The coupon code is invalid or expired.');
                }
                $discountCents = intdiv($grossCents * $percentBasisPoints + 5000, 10000);
            }
        }
        $subtotalCents = max(0, $grossCents - $discountCents);
        $taxCents = intdiv(
            $subtotalCents * self::TAX_RATE_BASIS_POINTS + 5000,
            10000
        );
        $totalCents = $subtotalCents + $taxCents;
        $amount = $totalCents / 100;
        $data['period'] = $period;
        $data['participantCount'] = $participantCount;
        $data['category'] = implode(', ', array_column(array_filter($items, static fn (array $item): bool => $item['category'] !== ''), 'name'))
            ?: 'Add-ons only';
        $data['selectedItems'] = implode('; ', array_map(
            static fn (array $item): string => $item['name'] . ' x' . $item['quantity'],
            $items
        ));
        $data['totalPrice'] = number_format($amount, 2, '.', '');
        $data['totalPriceEUR'] = $data['totalPrice'];
        $data['taxRate'] = self::TAX_RATE_BASIS_POINTS / 10000;
        $data['taxAmount'] = number_format($taxCents / 100, 2, '.', '');
        $data['paymentMethod'] = $gateway;
        $data['currency'] = $transactionCurrency;
        $data['preferredCurrency'] = $preferredCurrency;
        $data['transactionCurrency'] = $transactionCurrency;
        $data['currencyFallbackConfirmed'] = $currency['currencyFallbackConfirmed'];

        return compact(
            'data', 'items', 'amount', 'totalCents', 'grossCents', 'discountCents', 'taxCents', 'period',
            'preferredCurrency', 'transactionCurrency'
        );
    }

    public function effectivePeriod(array $periods, ?string $category = null): ?string
    {
        $index = array_search($periods['active'] ?? '', self::PERIODS, true);
        $index = $index === false ? 0 : $index;
        $today = gmdate('Y-m-d');
        while ($index < count(self::PERIODS) - 1) {
            $current = $periods[self::PERIODS[$index]] ?? [];
            $categoryDeadlines = is_array($current) && is_array($current['categoryDeadlines'] ?? null)
                ? $current['categoryDeadlines']
                : [];
            $deadline = is_array($current)
                ? (($category !== null ? ($categoryDeadlines[$category] ?? null) : null) ?? ($current['deadline'] ?? ''))
                : '';
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $deadline) || $deadline >= $today) {
                break;
            }
            $index++;
        }
        if ($index === count(self::PERIODS) - 1) {
            $current = $periods[self::PERIODS[$index]] ?? [];
            $categoryDeadlines = is_array($current) && is_array($current['categoryDeadlines'] ?? null)
                ? $current['categoryDeadlines']
                : [];
            $deadline = is_array($current)
                ? (($category !== null ? ($categoryDeadlines[$category] ?? null) : null) ?? ($current['deadline'] ?? ''))
                : '';
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $deadline) && $deadline < $today) {
                return null;
            }
        }
        return self::PERIODS[$index];
    }

    private function withDefaults(array $content): array
    {
        $defaults = [
            'registrationPeriods' => [
                'active' => 'Early Bird',
                'Early Bird' => ['deadline' => 'To Be Announced', 'categoryDeadlines' => []],
                'Mid-Term' => ['deadline' => 'To Be Announced', 'categoryDeadlines' => []],
                'On-Spot' => ['deadline' => 'To Be Announced', 'categoryDeadlines' => []],
            ],
            'fees' => [
                'Early Bird' => ['Speaker' => 649, 'Delegate' => 749, 'Poster' => 549, 'Student' => 399, 'Virtual' => 299],
                'Mid-Term' => ['Speaker' => 749, 'Delegate' => 849, 'Poster' => 649, 'Student' => 499, 'Virtual' => 399],
                'On-Spot' => ['Speaker' => 849, 'Delegate' => 949, 'Poster' => 749, 'Student' => 599, 'Virtual' => 499],
            ],
            'registrationPricing' => ['fixedItems' => []],
            'accommodation' => ['enabled' => false, 'pricePerNight' => 0, 'maxNights' => 5],
            'coupons' => [],
        ];
        foreach ($defaults as $key => $value) {
            if (!isset($content[$key]) || !is_array($content[$key])) {
                $content[$key] = $value;
            }
        }
        $content['accommodation'] = array_merge($defaults['accommodation'], $this->arrayValue($content['accommodation']));
        foreach ($defaults['fees'] as $period => $categories) {
            $savedFees = $this->arrayValue($content['fees'][$period] ?? null);
            $content['fees'][$period] = array_merge($categories, $savedFees);
        }
        $feeTableIsValid = true;
        foreach ($defaults['fees'] as $period => $categories) {
            foreach ($categories as $category => $defaultValue) {
                $value = $content['fees'][$period][$category] ?? null;
                if (!is_numeric($value) || (float) $value < 100 || (float) $value > 5000) {
                    $feeTableIsValid = false;
                    break 2;
                }
            }
        }
        if (!$feeTableIsValid) {
            $content['fees'] = $defaults['fees'];
        }
        $content['registrationPeriods'] = array_replace_recursive(
            $defaults['registrationPeriods'],
            $content['registrationPeriods']
        );
        $fixedItems = $this->arrayValue($content['registrationPricing']['fixedItems'] ?? null);
        $content['registrationPricing']['fixedItems'] = array_merge(
            $defaults['registrationPricing']['fixedItems'],
            $fixedItems
        );
        return $content;
    }

    private function arrayValue(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private function moneyToMinorUnits(mixed $value): ?int
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return null;
        }
        $amount = trim((string) $value);
        if (!preg_match('/^(\d{1,7})(?:\.(\d{1,2}))?$/', $amount, $matches)) {
            return null;
        }
        $fraction = str_pad($matches[2] ?? '', 2, '0');
        return ((int) $matches[1] * 100) + (int) $fraction;
    }

    private function percentToBasisPoints(mixed $value): ?int
    {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return null;
        }
        $percent = trim((string) $value);
        if (!preg_match('/^(\d{1,3})(?:\.(\d{1,2}))?$/', $percent, $matches)) {
            return null;
        }
        return ((int) $matches[1] * 100) + (int) str_pad($matches[2] ?? '', 2, '0');
    }

    private function couponUses(string $couponCode): int
    {
        $uses = 0;
        foreach ($this->store->submissions('register') as $record) {
            $code = strtoupper((string) ($record['data']['couponCode'] ?? ''));
            if ($code === $couponCode && in_array($record['paymentStatus'] ?? '', ['Pending', 'Paid'], true)) {
                $uses++;
            }
        }
        return $uses;
    }

    private function sanitize(array $input): array
    {
        $result = [];
        foreach ($input as $key => $value) {
            if (!is_string($key) || $key === '') {
                continue;
            }
            if (is_scalar($value) || $value === null) {
                $result[$key] = is_string($value) ? mb_substr($value, 0, 5000) : $value;
            }
        }
        return $result;
    }
}

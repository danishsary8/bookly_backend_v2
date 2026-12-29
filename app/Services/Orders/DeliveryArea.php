<?php

namespace App\Services\Orders;

use App\Models\CustomerAddress;
use App\Services\Settings\ShopSettings;
use Carbon\Carbon;

/**
 * Which delivery area an address is in, province detection, and what delivery costs there.
 * Phnom Penh is matched on the address's city or province, ignoring case, spaces and dashes
 * ("Phnom Penh", "phnom-penh", "PhnomPenh", "ភ្នំពេញ"); everywhere else counts as the provinces.
 */
class DeliveryArea
{
    public const PHNOM_PENH = 'phnom_penh';

    public const PROVINCES = 'provinces';

    /**
     * Complete list of Cambodia's 25 provinces/capital with standardized metadata.
     */
    public const PROVINCES_LIST = [
        [
            'code' => 'phnom_penh',
            'name_en' => 'Phnom Penh',
            'name_km' => 'ភ្នំពេញ',
            'name_zh' => '金边',
            'area' => self::PHNOM_PENH,
            'days_min' => 0,
            'days_max' => 1,
            'delivery_time_en' => 'Same day or next day',
            'delivery_time_km' => 'ថ្ងៃដដែល ឬថ្ងៃបន្ទាប់',
            'delivery_time_zh' => '当日或次日送达',
            'keywords' => ['phnompenh', 'ភ្នំពេញ', '金边'],
        ],
        [
            'code' => 'kandal',
            'name_en' => 'Kandal',
            'name_km' => 'កណ្តាល',
            'name_zh' => '干拉省',
            'area' => self::PROVINCES,
            'days_min' => 1,
            'days_max' => 2,
            'delivery_time_en' => '1 to 2 working days',
            'delivery_time_km' => '១ ទៅ ២ ថ្ងៃធ្វើការ',
            'delivery_time_zh' => '1 至 2 个工作日',
            'keywords' => ['kandal', 'កណ្តាល', 'កណ្ដាល', '干拉'],
        ],
        [
            'code' => 'siem_reap',
            'name_en' => 'Siem Reap',
            'name_km' => 'សៀមរាប',
            'name_zh' => '暹粒省',
            'area' => self::PROVINCES,
            'days_min' => 2,
            'days_max' => 3,
            'delivery_time_en' => '2 to 3 working days',
            'delivery_time_km' => '២ ទៅ ៣ ថ្ងៃធ្វើការ',
            'delivery_time_zh' => '2 至 3 个工作日',
            'keywords' => ['siemreap', 'សៀមរាប', '暹粒'],
        ],
        [
            'code' => 'battambang',
            'name_en' => 'Battambang',
            'name_km' => 'បាត់ដំបង',
            'name_zh' => '马德望省',
            'area' => self::PROVINCES,
            'days_min' => 2,
            'days_max' => 3,
            'delivery_time_en' => '2 to 3 working days',
            'delivery_time_km' => '២ ទៅ ៣ ថ្ងៃធ្វើការ',
            'delivery_time_zh' => '2 至 3 个工作日',
            'keywords' => ['battambang', 'បាត់ដំបង', '马德望'],
        ],
        [
            'code' => 'preah_sihanouk',
            'name_en' => 'Preah Sihanouk',
            'name_km' => 'ព្រះសីហនុ',
            'name_zh' => '西哈努克省',
            'area' => self::PROVINCES,
            'days_min' => 2,
            'days_max' => 3,
            'delivery_time_en' => '2 to 3 working days',
            'delivery_time_km' => '២ ទៅ ៣ ថ្ងៃធ្វើការ',
            'delivery_time_zh' => '2 至 3 个工作日',
            'keywords' => ['preahsihanouk', 'sihanoukville', 'sihanouk', 'kampongsom', 'ព្រះសីហនុ', 'កំពង់សោម', '西哈努克', '西港', '磅逊'],
        ],
        [
            'code' => 'kampot',
            'name_en' => 'Kampot',
            'name_km' => 'កំពត',
            'name_zh' => '贡布省',
            'area' => self::PROVINCES,
            'days_min' => 2,
            'days_max' => 3,
            'delivery_time_en' => '2 to 3 working days',
            'delivery_time_km' => '២ ទៅ ៣ ថ្ងៃធ្វើការ',
            'delivery_time_zh' => '2 至 3 个工作日',
            'keywords' => ['kampot', 'កំពត', '贡布'],
        ],
        [
            'code' => 'kep',
            'name_en' => 'Kep',
            'name_km' => 'កែប',
            'name_zh' => '白马省',
            'area' => self::PROVINCES,
            'days_min' => 2,
            'days_max' => 3,
            'delivery_time_en' => '2 to 3 working days',
            'delivery_time_km' => '២ ទៅ ៣ ថ្ងៃធ្វើការ',
            'delivery_time_zh' => '2 至 3 个工作日',
            'keywords' => ['kep', 'កែប', '白马'],
        ],
        [
            'code' => 'kampong_cham',
            'name_en' => 'Kampong Cham',
            'name_km' => 'កំពង់ចាម',
            'name_zh' => '磅湛省',
            'area' => self::PROVINCES,
            'days_min' => 2,
            'days_max' => 3,
            'delivery_time_en' => '2 to 3 working days',
            'delivery_time_km' => '២ ទៅ ៣ ថ្ងៃធ្វើការ',
            'delivery_time_zh' => '2 至 3 个工作日',
            'keywords' => ['kampongcham', 'កំពង់ចាម', '磅湛'],
        ],
        [
            'code' => 'kampong_chhnang',
            'name_en' => 'Kampong Chhnang',
            'name_km' => 'កំពង់ឆ្នាំង',
            'name_zh' => '磅清扬省',
            'area' => self::PROVINCES,
            'days_min' => 2,
            'days_max' => 3,
            'delivery_time_en' => '2 to 3 working days',
            'delivery_time_km' => '២ ទៅ ៣ ថ្ងៃធ្វើការ',
            'delivery_time_zh' => '2 至 3 个工作日',
            'keywords' => ['kampongchhnang', 'កំពង់ឆ្នាំង', '磅清扬'],
        ],
        [
            'code' => 'kampong_speu',
            'name_en' => 'Kampong Speu',
            'name_km' => 'កំពង់ស្ពឺ',
            'name_zh' => '实居省',
            'area' => self::PROVINCES,
            'days_min' => 2,
            'days_max' => 3,
            'delivery_time_en' => '2 to 3 working days',
            'delivery_time_km' => '២ ទៅ ៣ ថ្ងៃធ្វើការ',
            'delivery_time_zh' => '2 至 3 个工作日',
            'keywords' => ['kampongspeu', 'កំពង់ស្ពឺ', '实居', '磅士卑'],
        ],
        [
            'code' => 'kampong_thom',
            'name_en' => 'Kampong Thom',
            'name_km' => 'កំពង់ធំ',
            'name_zh' => '磅同省',
            'area' => self::PROVINCES,
            'days_min' => 2,
            'days_max' => 3,
            'delivery_time_en' => '2 to 3 working days',
            'delivery_time_km' => '២ ទៅ ៣ ថ្ងៃធ្វើការ',
            'delivery_time_zh' => '2 至 3 个工作日',
            'keywords' => ['kampongthom', 'កំពង់ធំ', '磅同', '磅通'],
        ],
        [
            'code' => 'koh_kong',
            'name_en' => 'Koh Kong',
            'name_km' => 'កោះកុង',
            'name_zh' => '国公省',
            'area' => self::PROVINCES,
            'days_min' => 2,
            'days_max' => 3,
            'delivery_time_en' => '2 to 3 working days',
            'delivery_time_km' => '២ ទៅ ៣ ថ្ងៃធ្វើការ',
            'delivery_time_zh' => '2 至 3 个工作日',
            'keywords' => ['kohkong', 'កោះកុង', '国公'],
        ],
        [
            'code' => 'kratie',
            'name_en' => 'Kratie',
            'name_km' => 'ក្រចេះ',
            'name_zh' => '桔井省',
            'area' => self::PROVINCES,
            'days_min' => 2,
            'days_max' => 3,
            'delivery_time_en' => '2 to 3 working days',
            'delivery_time_km' => '២ ទៅ ៣ ថ្ងៃធ្វើការ',
            'delivery_time_zh' => '2 至 3 个工作日',
            'keywords' => ['kratie', 'ក្រចេះ', '桔井'],
        ],
        [
            'code' => 'preah_vihear',
            'name_en' => 'Preah Vihear',
            'name_km' => 'ព្រះវិហារ',
            'name_zh' => '柏威夏省',
            'area' => self::PROVINCES,
            'days_min' => 2,
            'days_max' => 3,
            'delivery_time_en' => '2 to 3 working days',
            'delivery_time_km' => '២ ទៅ ៣ ថ្ងៃធ្វើការ',
            'delivery_time_zh' => '2 至 3 个工作日',
            'keywords' => ['preahvihear', 'ព្រះវិហារ', '柏威夏'],
        ],
        [
            'code' => 'pursat',
            'name_en' => 'Pursat',
            'name_km' => 'ពោធិ៍សាត់',
            'name_zh' => '菩萨省',
            'area' => self::PROVINCES,
            'days_min' => 2,
            'days_max' => 3,
            'delivery_time_en' => '2 to 3 working days',
            'delivery_time_km' => '២ ទៅ ៣ ថ្ងៃធ្វើការ',
            'delivery_time_zh' => '2 至 3 个工作日',
            'keywords' => ['pursat', 'ពោធិ៍សាត់', '菩萨'],
        ],
        [
            'code' => 'prey_veng',
            'name_en' => 'Prey Veng',
            'name_km' => 'ព្រៃវែង',
            'name_zh' => '波萝勉省',
            'area' => self::PROVINCES,
            'days_min' => 2,
            'days_max' => 3,
            'delivery_time_en' => '2 to 3 working days',
            'delivery_time_km' => '២ ទៅ ៣ ថ្ងៃធ្វើការ',
            'delivery_time_zh' => '2 至 3 个工作日',
            'keywords' => ['preyveng', 'ព្រៃវែង', '波萝勉', '波罗勉'],
        ],
        [
            'code' => 'svay_rieng',
            'name_en' => 'Svay Rieng',
            'name_km' => 'ស្វាយរៀង',
            'name_zh' => '柴桢省',
            'area' => self::PROVINCES,
            'days_min' => 2,
            'days_max' => 3,
            'delivery_time_en' => '2 to 3 working days',
            'delivery_time_km' => '២ ទៅ ៣ ថ្ងៃធ្វើការ',
            'delivery_time_zh' => '2 至 3 个工作日',
            'keywords' => ['svayrieng', 'ស្វាយរៀង', '柴桢'],
        ],
        [
            'code' => 'takeo',
            'name_en' => 'Takeo',
            'name_km' => 'តាកែវ',
            'name_zh' => '茶胶省',
            'area' => self::PROVINCES,
            'days_min' => 2,
            'days_max' => 3,
            'delivery_time_en' => '2 to 3 working days',
            'delivery_time_km' => '២ ទៅ ៣ ថ្ងៃធ្វើការ',
            'delivery_time_zh' => '2 至 3 个工作日',
            'keywords' => ['takeo', 'តាកែវ', '茶胶'],
        ],
        [
            'code' => 'tboung_khmum',
            'name_en' => 'Tboung Khmum',
            'name_km' => 'ត្បូងឃ្មុំ',
            'name_zh' => '特本克蒙省',
            'area' => self::PROVINCES,
            'days_min' => 2,
            'days_max' => 3,
            'delivery_time_en' => '2 to 3 working days',
            'delivery_time_km' => '២ ទៅ ៣ ថ្ងៃធ្វើការ',
            'delivery_time_zh' => '2 至 3 个工作日',
            'keywords' => ['tboungkhmum', 'ត្បូងឃ្មុំ', '特本克蒙'],
        ],
        [
            'code' => 'banteay_meanchey',
            'name_en' => 'Banteay Meanchey',
            'name_km' => 'បន្ទាយមានជ័យ',
            'name_zh' => '班迭棉吉省',
            'area' => self::PROVINCES,
            'days_min' => 2,
            'days_max' => 3,
            'delivery_time_en' => '2 to 3 working days',
            'delivery_time_km' => '២ ទៅ ៣ ថ្ងៃធ្វើការ',
            'delivery_time_zh' => '2 至 3 个工作日',
            'keywords' => ['banteaymeanchey', 'បន្ទាយមានជ័យ', '班迭棉吉', '卜迭棉芷'],
        ],
        [
            'code' => 'oddar_meanchey',
            'name_en' => 'Oddar Meanchey',
            'name_km' => 'ឧត្តរមានជ័យ',
            'name_zh' => '奥多棉吉省',
            'area' => self::PROVINCES,
            'days_min' => 2,
            'days_max' => 3,
            'delivery_time_en' => '2 to 3 working days',
            'delivery_time_km' => '២ ទៅ ៣ ថ្ងៃធ្វើការ',
            'delivery_time_zh' => '2 至 3 个工作日',
            'keywords' => ['oddarmeanchey', 'ឧត្តរមានជ័យ', '奥多棉吉', '奥多棉芷'],
        ],
        [
            'code' => 'pailin',
            'name_en' => 'Pailin',
            'name_km' => 'ប៉ៃលិន',
            'name_zh' => '拜林省',
            'area' => self::PROVINCES,
            'days_min' => 2,
            'days_max' => 3,
            'delivery_time_en' => '2 to 3 working days',
            'delivery_time_km' => '២ ទៅ ៣ ថ្ងៃធ្វើការ',
            'delivery_time_zh' => '2 至 3 个工作日',
            'keywords' => ['pailin', 'ប៉ៃលិន', '拜林'],
        ],
        [
            'code' => 'stung_treng',
            'name_en' => 'Stung Treng',
            'name_km' => 'ស្ទឹងត្រែង',
            'name_zh' => '上丁省',
            'area' => self::PROVINCES,
            'days_min' => 2,
            'days_max' => 3,
            'delivery_time_en' => '2 to 3 working days',
            'delivery_time_km' => '២ ទៅ ៣ ថ្ងៃធ្វើការ',
            'delivery_time_zh' => '2 至 3 个工作日',
            'keywords' => ['stungtreng', 'ស្ទឹងត្រែង', '上丁'],
        ],
        [
            'code' => 'mondulkiri',
            'name_en' => 'Mondulkiri',
            'name_km' => 'មណ្ឌលគិរី',
            'name_zh' => '蒙多基里省',
            'area' => self::PROVINCES,
            'days_min' => 3,
            'days_max' => 4,
            'delivery_time_en' => '3 to 4 working days',
            'delivery_time_km' => '៣ ទៅ ៤ ថ្ងៃធ្វើការ',
            'delivery_time_zh' => '3 至 4 个工作日',
            'keywords' => ['mondulkiri', 'មណ្ឌលគិរី', '蒙多基里'],
        ],
        [
            'code' => 'ratanakiri',
            'name_en' => 'Ratanakiri',
            'name_km' => 'រតនគិរី',
            'name_zh' => '拉达那基里省',
            'area' => self::PROVINCES,
            'days_min' => 3,
            'days_max' => 4,
            'delivery_time_en' => '3 to 4 working days',
            'delivery_time_km' => '៣ ទៅ ៤ ថ្ងៃធ្វើការ',
            'delivery_time_zh' => '3 至 4 个工作日',
            'keywords' => ['ratanakiri', 'រតនគិរី', '拉达那基里'],
        ],
    ];

    public static function for(?CustomerAddress $address): string
    {
        if ($address === null) {
            return self::PROVINCES;
        }

        return self::forPlace($address->city, $address->state);
    }

    /** The same rule for a city and province given separately (e.g. an order's saved shipping address). */
    public static function forPlace(?string $city, ?string $state): string
    {
        foreach ([$city, $state] as $part) {
            $flat = mb_strtolower(preg_replace('/[\s\-_.]+/u', '', (string) $part));
            if (str_contains($flat, 'phnompenh') || str_contains($flat, 'ភ្នំពេញ') || str_contains($flat, '金边')) {
                return self::PHNOM_PENH;
            }
        }

        return self::PROVINCES;
    }

    /**
     * Identify which province an address is in by matching against known aliases.
     * Returns the province record array, or null if no province matched.
     */
    public static function detectProvince(?string $city, ?string $state): ?array
    {
        $candidates = [];
        foreach ([$state, $city] as $part) {
            if ($part !== null && trim((string) $part) !== '') {
                $candidates[] = mb_strtolower(preg_replace('/[\s\-_.]+/u', '', (string) $part));
            }
        }

        if ($candidates === []) {
            return null;
        }

        foreach (self::PROVINCES_LIST as $prov) {
            foreach ($prov['keywords'] as $kw) {
                $flatKw = mb_strtolower(preg_replace('/[\s\-_.]+/u', '', $kw));
                foreach ($candidates as $cand) {
                    if (str_contains($cand, $flatKw)) {
                        return $prov;
                    }
                }
            }
        }

        return null;
    }

    /**
     * Delivery fee for an area or province, as a decimal string in USD.
     * Checks province-specific rate override in config('shop.shipping_fees.province_rates'),
     * falling back to the area fee (e.g. 1.50 for phnom_penh, 3.00 for provinces).
     */
    public static function fee(string $area, ?string $provinceCode = null): string
    {
        if ($provinceCode !== null) {
            $override = config("shop.shipping_fees.province_rates.{$provinceCode}");
            if ($override !== null && $override !== '') {
                return (string) $override;
            }
        }

        // Admins set the two area fees in Settings (shop_settings); config/shop.php is the default.
        $saved = app(ShopSettings::class)->all()[$area === self::PHNOM_PENH ? 'shipping_fee_phnom_penh' : 'shipping_fee_provinces'] ?? null;

        return $saved ?? ($area === self::PHNOM_PENH ? '1.50' : '3.00');
    }

    /**
     * Free delivery threshold in USD, or null if disabled.
     */
    public static function freeShippingThreshold(): ?string
    {
        $val = app(ShopSettings::class)->all()['free_shipping_threshold'];
        if ($val === null || $val === '' || (float) $val <= 0) {
            return null;
        }

        return (string) $val;
    }

    /**
     * Add working days (Monday-Saturday, excluding Sunday).
     */
    public static function addWorkingDays(Carbon $date, int $days): Carbon
    {
        $current = $date->copy();
        while ($days > 0) {
            $current->addDay();
            if ($current->isSunday()) {
                continue;
            }
            $days--;
        }

        return $current;
    }

    /**
     * Calculate estimated delivery timeframe and dates.
     */
    public static function estimate(?Carbon $placedAt, ?string $city, ?string $state): array
    {
        $tz = config('shop.timezone', 'Asia/Phnom_Penh');
        $base = $placedAt ? $placedAt->copy()->setTimezone($tz) : now($tz);

        // If placed after 16:00 (shop closing / courier cutoff), processing starts the next calendar day.
        $start = $base->copy();
        if ($start->hour >= 16) {
            $start->addDay();
        }
        // If start lands on Sunday, move to Monday
        if ($start->isSunday()) {
            $start->addDay();
        }

        $prov = self::detectProvince($city, $state);
        $area = self::forPlace($city, $state);

        $daysMin = $prov ? $prov['days_min'] : ($area === self::PHNOM_PENH ? 1 : 2);
        $daysMax = $prov ? $prov['days_max'] : ($area === self::PHNOM_PENH ? 2 : 3);

        // Phnom Penh delivers within one calendar day, including weekends.
        if ($area === self::PHNOM_PENH) {
            $daysMin = 0;
            $daysMax = 1;
            $earliest = $base->copy();
            $latest = $base->copy()->addDay();
        } else {
            $earliest = self::addWorkingDays($start, $daysMin);
            $latest = self::addWorkingDays($start, $daysMax);
        }

        $timeEn = $prov ? $prov['delivery_time_en'] : ($area === self::PHNOM_PENH ? '1 working day' : '2 to 3 working days');
        $timeKm = $prov ? $prov['delivery_time_km'] : ($area === self::PHNOM_PENH ? '១ ថ្ងៃធ្វើការ' : '២ ទៅ ៣ ថ្ងៃធ្វើការ');
        $timeZh = $prov ? $prov['delivery_time_zh'] : ($area === self::PHNOM_PENH ? '1 个工作日' : '2 至 3 个工作日');

        if ($area === self::PHNOM_PENH) {
            $timeEn = 'Same day or next day';
            $timeKm = 'ថ្ងៃដដែល ឬថ្ងៃបន្ទាប់';
            $timeZh = '当日或次日送达';
        }

        $formatted = $daysMin === $daysMax
            ? sprintf('%s (%s)', $timeEn, $earliest->format('D, j M'))
            : sprintf('%s (%s – %s)', $timeEn, $earliest->format('D, j M'), $latest->format('D, j M'));

        return [
            'days_min' => $daysMin,
            'days_max' => $daysMax,
            'delivery_time_en' => $timeEn,
            'delivery_time_km' => $timeKm,
            'delivery_time_zh' => $timeZh,
            'earliest_date' => $earliest->format('Y-m-d'),
            'latest_date' => $latest->format('Y-m-d'),
            'formatted' => $formatted,
        ];
    }

    /**
     * Return all 25 provinces with computed fees.
     */
    public static function allProvinces(): array
    {
        return array_map(function (array $p) {
            $fee = self::fee($p['area'], $p['code']);

            return [
                'code' => $p['code'],
                'name_en' => $p['name_en'],
                'name_km' => $p['name_km'],
                'name_zh' => $p['name_zh'],
                'area' => $p['area'],
                'fee_usd' => $fee,
                'days_min' => $p['days_min'],
                'days_max' => $p['days_max'],
                'delivery_time_en' => $p['delivery_time_en'],
                'delivery_time_km' => $p['delivery_time_km'],
                'delivery_time_zh' => $p['delivery_time_zh'],
            ];
        }, self::PROVINCES_LIST);
    }
}

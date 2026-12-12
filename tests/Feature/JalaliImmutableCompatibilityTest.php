<?php

declare(strict_types=1);

namespace Zarbinco\LaravelWorkdays\Tests\Feature;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Carbon as IlluminateCarbon;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Zarbinco\LaravelWorkdays\Calendars\JalaliCalendarAdapter;
use Zarbinco\LaravelWorkdays\Facades\Workday;
use Zarbinco\LaravelWorkdays\Rules\WorkdayRule;
use Zarbinco\LaravelWorkdays\Tests\TestCase;

final class JalaliImmutableCompatibilityTest extends TestCase
{
    #[DataProvider('datePairs')]
    public function test_jalali_holiday_keys_match_known_date_pairs(string $gregorian, array $jalali, string $key): void
    {
        $adapter = new JalaliCalendarAdapter;

        $this->assertSame($key, $adapter->monthDayFromGregorian(CarbonImmutable::parse($gregorian, 'UTC')));
        $this->assertSame($gregorian, $adapter->jalaliDateToGregorian(...$jalali)->toDateString());
    }

    public static function datePairs(): array
    {
        return [
            'leap Esfand' => ['2025-03-20', [1403, 12, 30], '12-30'],
            '1404 Nowruz' => ['2025-03-21', [1404, 1, 1], '01-01'],
            'nonleap Esfand' => ['2026-03-20', [1404, 12, 29], '12-29'],
            '1405 Nowruz' => ['2026-03-21', [1405, 1, 1], '01-01'],
            'start of Tir' => ['2026-06-22', [1405, 4, 1], '04-01'],
            'end of Shahrivar' => ['2025-09-22', [1404, 6, 31], '06-31'],
        ];
    }

    public function test_core_date_apis_accept_supported_inputs_without_mutating_objects(): void
    {
        $this->configureProfile(['holidays' => ['jalali' => ['01-01' => 'Nowruz']]]);
        $profile = Workday::profile('nowruz');
        $timezone = new DateTimeZone('Asia/Tehran');
        $datetime = '2026-03-21 00:30:00.123456';
        $inputs = ['2026-03-21', new DateTime($datetime, $timezone), new DateTimeImmutable($datetime, $timezone),
            new Carbon($datetime, $timezone), new CarbonImmutable($datetime, $timezone), new IlluminateCarbon($datetime, $timezone)];

        foreach ($inputs as $input) {
            $before = is_string($input) ? $input : $input->format('Y-m-d H:i:s.u e P U');
            $this->assertTrue($profile->isJalaliHoliday($input));
            $this->assertTrue($profile->isCalendarHoliday($input));
            $this->assertTrue($profile->isHoliday($input));
            $this->assertFalse($profile->isBusinessDay($input));
            $this->assertTrue($profile->isNonWorkingDay($input));

            $info = $profile->explain($input);
            $this->assertSame('2026-03-21', $info->date->toDateString());
            $this->assertCount(1, $info->reasons);
            $this->assertSame(['jalali_holiday', 'Nowruz', 'jalali', '01-01'], [
                $info->reasons[0]->type, $info->reasons[0]->title, $info->reasons[0]->calendar, $info->reasons[0]->key,
            ]);

            $next = $profile->nextBusinessDay($input);
            $this->assertInstanceOf(CarbonImmutable::class, $next);
            $this->assertSame('2026-03-22', $next->toDateString());
            if (! is_string($input)) {
                $this->assertSame('Asia/Tehran', $next->getTimezone()->getName());
                $this->assertSame($before, $input->format('Y-m-d H:i:s.u e P U'));
            }
        }

        $this->assertTrue($profile->isBusinessDay('2026-03-22'));
        $this->assertFalse($profile->isHoliday('2026-03-22'));
        $this->assertSame([], $profile->explain('2026-03-22')->reasons);
    }

    #[DataProvider('timezoneCases')]
    public function test_conversion_uses_local_dates_without_stringifying_the_input(string $instant, string $zone, string $offset, string $key): void
    {
        $originalDefault = date_default_timezone_get();
        date_default_timezone_set('Pacific/Apia');

        try {
            $date = CarbonImmutable::parse($instant)->setTimezone($zone)->settings(['toStringFormat' => 'd/m/Y']);
            $format = 'Y-m-d H:i:s.u e P U';
            $before = $date->format($format);
            $this->assertSame($offset, $date->format('P'));
            $this->assertSame($before, DateTime::createFromInterface($date)->format($format));
            $this->assertSame($key, (new JalaliCalendarAdapter)->monthDayFromGregorian($date));
            $this->assertSame($before, $date->format($format));
        } finally {
            date_default_timezone_set($originalDefault);
        }
    }

    public static function timezoneCases(): array
    {
        return [
            'before Nowruz in UTC' => ['2026-03-20T21:00:00.123456Z', 'UTC', '+00:00', '12-29'],
            'same instant on Nowruz in Tehran' => ['2026-03-20T21:00:00.123456Z', 'Asia/Tehran', '+03:30', '01-01'],
            'same instant before Nowruz in Honolulu' => ['2026-03-20T21:00:00.123456Z', 'Pacific/Honolulu', '-10:00', '12-29'],
            'midnight in Berlin' => ['2026-03-20T23:00:00.123456Z', 'Europe/Berlin', '+01:00', '01-01'],
            'Berlin spring transition' => ['2026-03-29T01:30:00.123456Z', 'Europe/Berlin', '+02:00', '01-09'],
            'first New York fall-back hour' => ['2026-11-01T05:30:00.123456Z', 'America/New_York', '-04:00', '08-10'],
            'second New York fall-back hour' => ['2026-11-01T06:30:00.123456Z', 'America/New_York', '-05:00', '08-10'],
        ];
    }

    public function test_public_date_predicate_retains_a_local_date_absent_from_the_php_default_timezone(): void
    {
        $this->configureProfile(['holidays' => ['jalali' => ['10-09' => 'Closure']]]);
        $originalDefault = date_default_timezone_get();
        date_default_timezone_set('Pacific/Apia');

        try {
            $date = CarbonImmutable::parse('2011-12-30 12:00:00', 'UTC');
            $this->assertTrue(Workday::profile('nowruz')->isJalaliHoliday($date));
        } finally {
            date_default_timezone_set($originalDefault);
        }
    }

    public function test_extra_working_day_reopens_overlapping_holidays_and_preserves_their_reasons(): void
    {
        $this->configureProfile(['holidays' => ['jalali' => []]]);
        $this->assertFalse(Workday::profile('nowruz')->isJalaliHoliday('2026-03-21'));

        $this->configureProfile([
            'holidays' => ['gregorian' => ['03-21' => 'Gregorian closure'], 'jalali' => ['01-01' => 'Nowruz'], 'hijri' => ['10-02' => 'Hijri closure']],
            'custom_holidays' => ['2026-03-21' => 'Custom closure'],
            'extra_working_days' => ['2026-03-21' => 'Reopened'],
        ]);
        $profile = Workday::profile('nowruz');
        $date = new CarbonImmutable('2026-03-21', 'Asia/Tehran');
        $this->assertTrue($profile->isJalaliHoliday($date));
        $this->assertTrue($profile->isCalendarHoliday($date));
        $this->assertTrue($profile->isBusinessDay($date));
        $this->assertFalse($profile->isHoliday($date));
        $this->assertFalse($profile->isNonWorkingDay($date));

        $reasons = $profile->explain($date)->toArray()['reasons'];
        $this->assertSame(['gregorian_holiday', 'jalali_holiday', 'hijri_holiday', 'custom_holiday', 'extra_working_day'], array_column($reasons, 'type'));
        $this->assertSame(['03-21', '01-01', '10-02', '2026-03-21', '2026-03-21'], array_column($reasons, 'key'));
        $this->assertSame(['extra_working_day', 'extra_working_day', 'extra_working_day', 'extra_working_day', null], array_column($reasons, 'overridden_by'));
    }

    #[DataProvider('startPolicies')]
    public function test_day_calculations_skip_leap_esfand_and_nowruz(bool $includeStart, int $days): void
    {
        config()->set('workdays.definitions.include_start_date', $includeStart);
        $this->configureProfile(['holidays' => ['jalali' => ['12-30' => 'Leap Esfand', '01-01' => 'Nowruz']]]);
        $profile = Workday::profile('nowruz');
        $before = new CarbonImmutable('2025-03-19', 'Asia/Tehran');
        $after = new CarbonImmutable('2025-03-22', 'Asia/Tehran');

        $this->assertSame('2025-03-22', $profile->nextBusinessDay($before)->toDateString());
        $this->assertSame('2025-03-19', $profile->previousBusinessDay($after)->toDateString());
        $this->assertSame('2025-03-22', $profile->addBusinessDays($before, $days)->toDateString());
        $this->assertSame('2025-03-19', $profile->subBusinessDays($after, $days)->toDateString());
        $this->assertSame($days, $profile->diffBusinessDays($before, $after));

        $result = $profile->calculate($before, $days)->toArray();
        $this->assertSame('2025-03-22', $result['result_date']);
        $this->assertSame(3, $result['calendar_days']);
        $this->assertSame(['2025-03-20', '2025-03-21'], $result['skipped_dates']);
        $this->assertTrue($profile->isBusinessDay('2026-03-20'));
        $this->assertTrue($profile->isJalaliHoliday('2026-03-21'));
    }

    public static function startPolicies(): array
    {
        return ['exclude start' => [false, 1], 'include start' => [true, 2]];
    }

    public function test_working_minutes_and_carbon_macros_skip_the_jalali_holiday(): void
    {
        $this->configureProfile([
            'holidays' => ['jalali' => ['01-01' => 'Nowruz']],
            'working_hours' => array_fill_keys(range(1, 7), [['09:00', '17:00']]),
        ]);
        $profile = Workday::profile('nowruz');
        $start = new CarbonImmutable('2026-03-21 10:00:00.123456', 'Asia/Tehran');
        $mutable = IlluminateCarbon::instance($start);
        $expected = '2026-03-22 10:00:00.000000 +03:30';
        $format = 'Y-m-d H:i:s.u P';

        $this->assertFalse($profile->isBusinessTime($start));
        $this->assertSame([], $profile->workingWindowsFor($start));
        $this->assertSame($expected, $profile->addBusinessMinutes($start, 60)->format($format));
        $this->assertTrue($start->workdayIsCalendarHoliday('nowruz'));
        $this->assertInstanceOf(CarbonImmutable::class, $start->workdayAddBusinessMinutes(60, 'nowruz'));
        $macro = $mutable->workdayAddBusinessMinutes(60, 'nowruz');
        $this->assertInstanceOf(IlluminateCarbon::class, $macro);
        $this->assertSame($expected, $macro->format($format));
        $this->assertSame('2026-03-21 10:00:00.123456 +03:30', $mutable->format($format));
    }

    public function test_validation_slots_and_reverse_planning_respect_nowruz(): void
    {
        $this->configureProfile([
            'holidays' => ['jalali' => ['01-01' => 'Nowruz']],
            'working_hours' => array_fill_keys(range(1, 7), [['09:00', '10:00']]),
        ]);
        $timezone = 'Asia/Tehran';
        $nowruz = new CarbonImmutable('2026-03-21 09:00:00', $timezone);
        $validator = Validator::make(['date' => $nowruz], ['date' => [WorkdayRule::nonWorkingDay('nowruz')]]);
        $this->assertTrue($validator->passes());

        $slots = Workday::deliverySlots($nowruz, [
            'profile' => 'nowruz', 'timezone' => $timezone, 'days' => 2,
            'duration_minutes' => 60, 'step_minutes' => 60,
        ]);
        $this->assertCount(1, $slots->slots);
        $this->assertSame('2026-03-22 09:00 +03:30', $slots->slots[0]->startsAt->setTimezone($timezone)->format('Y-m-d H:i P'));

        $plan = [
            'timezone' => $timezone,
            'profile_timezones' => ['nowruz' => $timezone],
            'stages' => [['id' => 'prepare', 'type' => 'work', 'profile' => 'nowruz', 'minutes' => 60]],
        ];
        $reverse = Workday::reversePlanDelivery($nowruz, $plan, ['lookback_days' => 2]);
        $this->assertTrue($reverse->feasible);
        $format = 'Y-m-d H:i:s.u P';
        $this->assertSame('2026-03-20 09:00:00.000000 +03:30', $reverse->latestOrderAt->setTimezone($timezone)->format($format));
        $this->assertSame('2026-03-20 10:00:00.000000 +03:30', $reverse->estimatedCompletionAt->setTimezone($timezone)->format($format));
    }

    private function configureProfile(array $config): void
    {
        config()->set('workdays.definitions.profiles.nowruz', ['weekends' => [], ...$config]);
    }
}

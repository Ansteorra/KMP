<?php
declare(strict_types=1);

namespace App\Test\TestCase\View\Helper;

use App\View\Helper\TimezoneHelper;
use Cake\I18n\DateTime;
use Cake\TestSuite\TestCase;
use Cake\View\View;

/**
 * Date/time input helpers used by quarter-hour form controls.
 */
class TimezoneHelperInputTest extends TestCase
{
    private TimezoneHelper $Timezone;

    protected function setUp(): void
    {
        parent::setUp();
        $this->Timezone = new TimezoneHelper(new View());
    }

    public function testQuarterHourOptionsCoverTheDayInFifteenMinuteSteps(): void
    {
        $options = $this->Timezone->quarterHourOptions();

        $this->assertCount(96, $options);
        $this->assertSame('12:00 AM', $options['00:00']);
        $this->assertSame('9:15 AM', $options['09:15']);
        $this->assertSame('12:30 PM', $options['12:30']);
        $this->assertSame('11:45 PM', $options['23:45']);
        $this->assertArrayNotHasKey('09:10', $options);
    }

    public function testQuarterHourOptionsRetainAnExistingOffQuarterTimeInOrder(): void
    {
        $options = $this->Timezone->quarterHourOptions('09:10');

        $this->assertCount(97, $options);
        $this->assertSame('9:10 AM', $options['09:10']);
        $keys = array_keys($options);
        $this->assertSame('09:10', $keys[array_search('09:00', $keys, true) + 1]);
        $this->assertCount(96, $this->Timezone->quarterHourOptions('9:10'));
        $this->assertCount(96, $this->Timezone->quarterHourOptions('09:15'));
    }

    public function testDateTimeInputPartsAcceptsFormValuesAndDateObjects(): void
    {
        $this->assertSame(
            ['date' => '2027-02-10', 'time' => '09:15'],
            $this->Timezone->dateTimeInputParts('2027-02-10T09:15'),
        );
        $this->assertSame(
            ['date' => '2027-02-10', 'time' => '18:30'],
            $this->Timezone->dateTimeInputParts('2027-02-10 18:30:00'),
        );
        $this->assertSame(
            ['date' => '2027-02-10', 'time' => '07:45'],
            $this->Timezone->dateTimeInputParts(new DateTime('2027-02-10 07:45:00')),
        );
        $this->assertSame(['date' => '', 'time' => ''], $this->Timezone->dateTimeInputParts(null));
        $this->assertSame(['date' => '', 'time' => ''], $this->Timezone->dateTimeInputParts('2027-02-10'));
    }
}

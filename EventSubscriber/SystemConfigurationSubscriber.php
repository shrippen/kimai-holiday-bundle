<?php

namespace KimaiPlugin\HolidayBundle\EventSubscriber;

use App\Event\SystemConfigurationEvent;
use App\Form\Model\Configuration;
use App\Form\Model\SystemConfiguration as SystemConfigurationModel;
use KimaiPlugin\HolidayBundle\Enum\CalculationMode;
use KimaiPlugin\HolidayBundle\Service\HolidayConfiguration;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Validator\Constraints\PositiveOrZero;
use Symfony\Component\Validator\Constraints\Range;

class SystemConfigurationSubscriber implements EventSubscriberInterface
{
    private const FIRST_YEAR = 2000;
    private const LAST_YEAR = 2100;

    public static function getSubscribedEvents(): array
    {
        return [
            SystemConfigurationEvent::class => [['onSystemConfiguration', 100], ['onCarryOver', 90]],
        ];
    }

    public function onSystemConfiguration(SystemConfigurationEvent $event): void
    {
        $event->addConfiguration(
            (new SystemConfigurationModel('holiday'))
                ->setTranslation('holiday.settings_section')
                ->setTranslationDomain('messages')
                ->setConfiguration([
                    (new Configuration('holiday.absence_comment_required'))
                        ->setLabel('holiday.absence_comment_required')
                        ->setTranslationDomain('messages')
                        ->setRequired(false)
                        ->setType(CheckboxType::class),
                    (new Configuration('holiday.allow_half_day_vacation'))
                        ->setLabel('holiday.allow_half_day_vacation')
                        ->setTranslationDomain('messages')
                        ->setRequired(false)
                        ->setType(CheckboxType::class)
                        ->setValue(true),
                    (new Configuration('holiday.restrict_timesheets_to_workdays'))
                        ->setLabel('holiday.restrict_timesheets_to_workdays')
                        ->setTranslationDomain('messages')
                        ->setRequired(false)
                        ->setType(CheckboxType::class),
                    (new Configuration('holiday.absence_project_id'))
                        ->setLabel('holiday.absence_project_id')
                        ->setTranslationDomain('messages')
                        ->setRequired(false)
                        ->setType(IntegerType::class),
                    (new Configuration('holiday.absence_activity_id'))
                        ->setLabel('holiday.absence_activity_id')
                        ->setTranslationDomain('messages')
                        ->setRequired(false)
                        ->setType(IntegerType::class),
                    (new Configuration('holiday.update_check'))
                        ->setLabel('holiday.update_check')
                        ->setTranslationDomain('messages')
                        ->setRequired(false)
                        ->setType(CheckboxType::class)
                        ->setValue(true)
                        ->setOptions(['help' => 'holiday.update_check.help']),
                ])
        );

        $this->addCalculationSection($event);
    }

    // Own section: how each kind of absence and public holidays count against the expected time.
    private function addCalculationSection(SystemConfigurationEvent $event): void
    {
        $modeOptions = [
            'choices' => [
                'holiday.calc_mode.compensate' => CalculationMode::COMPENSATE->value,
                'holiday.calc_mode.reduce' => CalculationMode::REDUCE->value,
            ],
            'choice_translation_domain' => 'messages',
        ];

        $event->addConfiguration(
            (new SystemConfigurationModel('holiday_calculation'))
                ->setTranslation('holiday.calculation_modes_section')
                ->setTranslationDomain('messages')
                ->setConfiguration([
                    (new Configuration('holiday.calculation_mode_vacation'))
                        ->setLabel('holiday.calculation_mode_vacation')
                        ->setTranslationDomain('messages')
                        ->setRequired(false)
                        ->setType(ChoiceType::class)
                        ->setOptions($modeOptions + ['help' => 'holiday.calculation_modes_help']),
                    (new Configuration('holiday.calculation_mode_sickness'))
                        ->setLabel('holiday.calculation_mode_sickness')
                        ->setTranslationDomain('messages')
                        ->setRequired(false)
                        ->setType(ChoiceType::class)
                        ->setOptions($modeOptions),
                    (new Configuration('holiday.calculation_mode_sickness_relative'))
                        ->setLabel('holiday.calculation_mode_sickness_relative')
                        ->setTranslationDomain('messages')
                        ->setRequired(false)
                        ->setType(ChoiceType::class)
                        ->setOptions($modeOptions),
                    (new Configuration('holiday.calculation_mode_other'))
                        ->setLabel('holiday.calculation_mode_other')
                        ->setTranslationDomain('messages')
                        ->setRequired(false)
                        ->setType(ChoiceType::class)
                        ->setOptions($modeOptions),
                    (new Configuration('holiday.calculation_mode_public_holiday'))
                        ->setLabel('holiday.calculation_mode_public_holiday')
                        ->setTranslationDomain('messages')
                        ->setRequired(false)
                        ->setType(ChoiceType::class)
                        ->setOptions($modeOptions),
                ])
        );
    }

    public function onCarryOver(SystemConfigurationEvent $event): void
    {
        // e.g. "March" => 3; the days expire at the end of the month
        $months = ['holiday.carry_over.never' => HolidayConfiguration::CARRY_OVER_NEVER];
        for ($month = 1; $month <= 12; ++$month) {
            $months['holiday.carry_over.month_' . $month] = $month;
        }

        $event->addConfiguration(
            (new SystemConfigurationModel('holiday_carry_over'))
                ->setTranslation('holiday.carry_over_section')
                ->setTranslationDomain('messages')
                ->setConfiguration([
                    (new Configuration('holiday.carry_over_from_year'))
                        ->setLabel('holiday.carry_over_from_year')
                        ->setTranslationDomain('messages')
                        ->setRequired(false)
                        ->setType(IntegerType::class)
                        ->setConstraints([new Range(min: self::FIRST_YEAR, max: self::LAST_YEAR)])
                        ->setOptions(['help' => 'holiday.carry_over_from_year_help']),
                    (new Configuration('holiday.carry_over_max_days'))
                        ->setLabel('holiday.carry_over_max_days')
                        ->setTranslationDomain('messages')
                        ->setRequired(false)
                        ->setType(IntegerType::class)
                        ->setConstraints([new PositiveOrZero()])
                        ->setOptions(['help' => 'holiday.carry_over_max_days_help']),
                    (new Configuration('holiday.carry_over_until_month'))
                        ->setLabel('holiday.carry_over_until_month')
                        ->setTranslationDomain('messages')
                        ->setType(ChoiceType::class)
                        ->setValue(HolidayConfiguration::CARRY_OVER_DEFAULT_MONTH)
                        ->setOptions(['choices' => $months, 'choice_translation_domain' => 'messages']),
                ])
        );
    }
}

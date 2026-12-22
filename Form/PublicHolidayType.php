<?php

namespace KimaiPlugin\HolidayBundle\Form;

use App\Form\Type\DatePickerType;
use KimaiPlugin\HolidayBundle\Entity\PublicHoliday;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Range;

class PublicHolidayType extends AbstractType
{
    /** Width of the column. */
    private const NAME_LENGTH = 255;

    /** The years Kimai's date picker takes; the server gets others too, e.g. 1/2/31 as year 31. */
    private const FIRST_DAY = '1900-01-01';
    private const LAST_DAY = '2099-12-31';

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('date', DatePickerType::class, [
                'label' => 'holiday.public_holiday.date',
                'input' => 'datetime_immutable',
                'constraints' => [new NotBlank(), new Range(min: self::FIRST_DAY, max: self::LAST_DAY)],
                // The entity takes no empty date: keep its old one, NotBlank reports the field
                'setter' => static function (PublicHoliday $holiday, ?\DateTimeImmutable $date): void {
                    if ($date !== null) {
                        $holiday->setDate($date);
                    }
                },
            ])
            ->add('name', TextType::class, [
                'label' => 'holiday.public_holiday.name',
                // An empty input would be null, which the entity does not take
                'empty_data' => '',
                'constraints' => [new NotBlank(), new Length(max: self::NAME_LENGTH)],
            ])
            ->add('halfDay', CheckboxType::class, [
                'label' => 'holiday.public_holiday.half_day',
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => PublicHoliday::class,
            'translation_domain' => 'messages',
        ]);
    }
}

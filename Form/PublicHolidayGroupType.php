<?php

namespace KimaiPlugin\HolidayBundle\Form;

use KimaiPlugin\HolidayBundle\Entity\PublicHolidayGroup;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

class PublicHolidayGroupType extends AbstractType
{
    /** Widths of the columns. */
    private const NAME_LENGTH = 100;
    private const AREA_LENGTH = 64;

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, [
                'label' => 'holiday.public_holiday.group_name',
                // An empty input would be null, which the entity does not take
                'empty_data' => '',
                'constraints' => [new NotBlank(), new Length(max: self::NAME_LENGTH)],
            ])
            ->add('country', TextType::class, [
                'label' => 'holiday.public_holiday.country',
                'required' => false,
                'help' => 'holiday.public_holiday.country_help',
                'constraints' => [new Length(max: self::AREA_LENGTH)],
            ])
            ->add('region', TextType::class, [
                'label' => 'holiday.public_holiday.region',
                'required' => false,
                'help' => 'holiday.public_holiday.region_help',
                'constraints' => [new Length(max: self::AREA_LENGTH)],
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => PublicHolidayGroup::class,
            'translation_domain' => 'messages',
        ]);
    }
}

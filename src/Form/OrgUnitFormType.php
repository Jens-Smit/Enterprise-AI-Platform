<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\OrgUnit;
use App\Enum\OrgUnitType;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<\App\Entity\OrgUnit>
 */
final class OrgUnitFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, ['label' => 'Name', 'empty_data' => ''])
            ->add('type', EnumType::class, ['label' => 'Art', 'class' => OrgUnitType::class, 'choice_label' => static fn (OrgUnitType $t): string => $t->label()])
            ->add('parent', EntityType::class, [
                'label' => 'Übergeordnete Einheit',
                'class' => OrgUnit::class,
                'choices' => $options['parents'],
                'choice_label' => static fn (OrgUnit $u): string => $u->getPath(),
                'required' => false,
                'placeholder' => '– oberste Ebene –',
            ])
            ->add('monthlyTokenBudget', IntegerType::class, ['label' => 'Monatliches Token-Budget inkl. Unterheiten (leer = unbegrenzt)', 'required' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => OrgUnit::class]);
        $resolver->setRequired(['parents']);
    }
}

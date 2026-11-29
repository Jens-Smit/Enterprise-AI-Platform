<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * @extends AbstractType<array<string, mixed>>
 */
final class KnowledgeEntryType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('title', TextType::class, ['label' => 'Titel', 'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 255)]])
            ->add('content', TextareaType::class, ['label' => 'Inhalt', 'attr' => ['rows' => 16], 'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 500000)]]);
        if ($options['with_restrictions']) {
            $builder->add('restrictedUnits', EntityType::class, RestrictionField::options($options['units']));
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['with_restrictions' => true, 'units' => []]);
        $resolver->setAllowedTypes('with_restrictions', 'bool');
    }
}

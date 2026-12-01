<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\Role;
use App\Enum\Permission;
use App\Enum\RoleScope;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<\App\Entity\Role>
 */
final class RoleFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $locked = $options['locked'];
        $builder
            ->add('name', TextType::class, ['label' => 'Name', 'empty_data' => '', 'disabled' => $locked])
            ->add('description', TextareaType::class, ['label' => 'Beschreibung', 'required' => false, 'attr' => ['rows' => 2]])
            ->add('scope', EnumType::class, [
                'label' => 'Geltungsbereich',
                'class' => RoleScope::class,
                'choice_label' => static fn (RoleScope $s): string => $s->label(),
                'disabled' => $locked,
                'help' => '"Eigene Einheiten" wirkt nur für Berechtigungen, die sich auf Einheiten beschränken lassen (Agenten, Wissen, Freigaben, Nutzung); alle anderen werden dann nicht gewährt.',
            ])
            ->add('permissions', EnumType::class, [
                'label' => 'Berechtigungen',
                'class' => Permission::class,
                'multiple' => true,
                'expanded' => true,
                'required' => false,
                'disabled' => $locked,
                'choice_label' => static fn (Permission $p): string => $p->label().($p->isUnitScopable() ? '' : ' (nur unternehmensweit)'),
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => Role::class, 'locked' => false]);
        $resolver->setAllowedTypes('locked', 'bool');
    }
}

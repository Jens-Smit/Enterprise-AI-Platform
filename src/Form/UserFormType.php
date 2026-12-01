<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\OrgUnit;
use App\Entity\Role;
use App\Entity\User;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Roles are not mapped: the controller applies only changes to roles the actor may grant
 * (see App\Security\RoleAssignmentGuard), so existing higher roles are never dropped silently.
 *
 * @extends AbstractType<\App\Entity\User>
 */
final class UserFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $self = $options['is_self'];
        $builder
            ->add('email', EmailType::class, ['label' => 'E-Mail', 'empty_data' => '', 'disabled' => !$options['is_new']])
            ->add('displayName', TextType::class, ['label' => 'Anzeigename', 'empty_data' => ''])
            ->add('orgUnits', EntityType::class, [
                'label' => 'Organisationseinheiten',
                'class' => OrgUnit::class,
                'choices' => $options['units'],
                'choice_label' => static fn (OrgUnit $u): string => $u->getPath(),
                'multiple' => true,
                'expanded' => true,
                'required' => false,
                'by_reference' => false,
            ])
            ->add('roles', EntityType::class, [
                'label' => 'Rollen',
                'class' => Role::class,
                'choices' => $options['grantable_roles'],
                'choice_label' => static fn (Role $r): string => $r->getName().' ('.$r->getScope()->label().')',
                'multiple' => true,
                'expanded' => true,
                'required' => false,
                'mapped' => false,
                'disabled' => $self,
                'help' => $self ? 'Eigene Rollen können nur von einer anderen berechtigten Person geändert werden.' : 'Es werden nur Rollen angezeigt, deren Berechtigungen Sie selbst besitzen.',
            ]);
        if (!$options['is_new']) {
            $builder->add('active', CheckboxType::class, ['label' => 'Konto aktiv', 'required' => false, 'disabled' => $self]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => User::class, 'is_new' => false, 'is_self' => false]);
        $resolver->setRequired(['units', 'grantable_roles']);
        $resolver->setAllowedTypes('is_new', 'bool');
        $resolver->setAllowedTypes('is_self', 'bool');
    }
}

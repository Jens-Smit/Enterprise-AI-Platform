<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * New password with confirmation. Strength is checked offline (no external breach API).
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class NewPasswordType extends AbstractType
{
    public const MIN_LENGTH = 12;

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        if ($options['require_current']) {
            $builder->add('currentPassword', PasswordType::class, [
                'label' => 'Aktuelles Passwort',
                'mapped' => false,
                'attr' => ['autocomplete' => 'current-password'],
                'constraints' => [new Assert\NotBlank()],
            ]);
        }
        $builder->add('plainPassword', RepeatedType::class, [
            'type' => PasswordType::class,
            'mapped' => false,
            'invalid_message' => 'Die Passwörter stimmen nicht überein.',
            'first_options' => ['label' => 'Neues Passwort', 'attr' => ['autocomplete' => 'new-password'], 'help' => \sprintf('Mindestens %d Zeichen. Eine Passphrase aus mehreren Wörtern ist ideal.', self::MIN_LENGTH)],
            'second_options' => ['label' => 'Neues Passwort wiederholen', 'attr' => ['autocomplete' => 'new-password']],
            'constraints' => [
                new Assert\NotBlank(),
                new Assert\Length(min: self::MIN_LENGTH, max: 4096),
                new Assert\PasswordStrength(minScore: Assert\PasswordStrength::STRENGTH_MEDIUM, message: 'Das Passwort ist zu schwach. Verwenden Sie ein längeres oder vielfältigeres Passwort.'),
            ],
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['require_current' => false]);
        $resolver->setAllowedTypes('require_current', 'bool');
    }
}

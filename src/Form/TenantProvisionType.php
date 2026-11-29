<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * @extends AbstractType<array<string, mixed>>
 */
final class TenantProvisionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, ['label' => 'Unternehmensname', 'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 160)]])
            ->add('slug', TextType::class, ['label' => 'Kürzel', 'help' => 'Kleinbuchstaben, Ziffern, Bindestriche', 'constraints' => [new Assert\NotBlank(), new Assert\Regex('/^[a-z0-9][a-z0-9-]{1,78}[a-z0-9]$/')]])
            ->add('adminName', TextType::class, ['label' => 'Name des Unternehmensadministrators', 'constraints' => [new Assert\NotBlank(), new Assert\Length(max: 160)]])
            ->add('adminEmail', EmailType::class, ['label' => 'E-Mail des Unternehmensadministrators', 'constraints' => [new Assert\NotBlank(), new Assert\Email(), new Assert\Length(max: 180)]]);
    }
}

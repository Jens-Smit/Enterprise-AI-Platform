<?php

declare(strict_types=1);

namespace App\Form;

use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Upload form. Content validation (type sniffing, size, container checks) happens in
 * App\Knowledge\UploadPolicy; this form only ensures that a file is present.
 *
 * @extends AbstractType<array<string, mixed>>
 */
final class DocumentUploadType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('file', FileType::class, [
                'label' => 'Datei',
                'help' => 'Erlaubt: PDF, DOCX, ODT, TXT, Markdown, CSV, HTML.',
                'constraints' => [new Assert\NotNull(message: 'Bitte eine Datei auswählen.')],
                'attr' => ['accept' => '.pdf,.docx,.odt,.txt,.md,.markdown,.csv,.html,.htm'],
            ])
            ->add('title', TextType::class, ['label' => 'Titel (optional, sonst Dateiname)', 'required' => false, 'constraints' => [new Assert\Length(max: 255)]])
            ->add('restrictedUnits', EntityType::class, RestrictionField::options($options['units']));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired(['units']);
    }
}

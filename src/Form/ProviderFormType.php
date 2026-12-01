<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\LlmProvider;
use App\Entity\OrgUnit;
use App\Enum\ProviderType;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\UrlType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Provider configuration. The API key is write-only: it is never rendered back into the form.
 *
 * @extends AbstractType<\App\Entity\LlmProvider>
 */
final class ProviderFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        /** @var LlmProvider|null $provider */
        $provider = $options['data'] ?? null;
        $builder
            ->add('name', TextType::class, ['label' => 'Name', 'empty_data' => ''])
            ->add('type', EnumType::class, ['label' => 'Typ', 'class' => ProviderType::class, 'choice_label' => static fn (ProviderType $t): string => $t->label()])
            ->add('baseUrl', UrlType::class, [
                'label' => 'Basis-URL',
                'required' => false,
                'default_protocol' => null,
                'help' => 'Pflicht für Ollama (z. B. http://ollama:11434) und OpenAI-kompatible Endpunkte (z. B. https://llm.intern/v1). Für Cloud-Anbieter leer lassen.',
            ])
            ->add('apiKey', PasswordType::class, [
                'label' => 'API-Schlüssel',
                'mapped' => false,
                'required' => false,
                'always_empty' => true,
                'attr' => ['autocomplete' => 'off'],
                'constraints' => [new Assert\Length(max: 4096)],
                'help' => null !== $provider && $provider->hasApiKey()
                    ? \sprintf('Gespeichert (endet auf …%s). Leer lassen, um den Schlüssel beizubehalten.', $provider->getApiKeyHint())
                    : 'Wird verschlüsselt gespeichert und nie wieder angezeigt.',
            ])
            ->add('removeApiKey', CheckboxType::class, ['label' => 'Gespeicherten Schlüssel entfernen', 'mapped' => false, 'required' => false])
            ->add('timeoutSeconds', IntegerType::class, ['label' => 'Timeout (Sekunden)', 'empty_data' => '60'])
            ->add('dataRegion', TextType::class, ['label' => 'Datenregion / Verarbeitungsort', 'required' => false, 'help' => 'z. B. "EU (Frankfurt)" oder "On-Premise"'])
            ->add('allowPersonalData', CheckboxType::class, ['label' => 'Darf personenbezogene Daten verarbeiten (AVV liegt vor)', 'required' => false])
            ->add('contractNotes', TextareaType::class, ['label' => 'Vertrags- und Datenschutzhinweise', 'required' => false, 'attr' => ['rows' => 3]])
            ->add('allowedUnits', EntityType::class, [
                'label' => 'Nur für diese Einheiten nutzbar',
                'class' => OrgUnit::class,
                'choices' => $options['units'],
                'choice_label' => static fn (OrgUnit $u): string => $u->getPath(),
                'multiple' => true,
                'expanded' => true,
                'required' => false,
                'help' => 'Leer = alle Einheiten.',
            ])
            ->add('enabled', CheckboxType::class, ['label' => 'Aktiv', 'required' => false])
            ->add('approved', CheckboxType::class, [
                'label' => 'Für den Einsatz freigegeben (Datenschutz/Compliance geprüft)',
                'mapped' => false,
                'required' => false,
                'data' => null !== $provider && $provider->isApproved(),
                'help' => 'Ohne Freigabe können Agenten mit Modellen dieses Providers nicht getestet oder aktiviert werden.',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => LlmProvider::class]);
        $resolver->setRequired(['units']);
    }
}

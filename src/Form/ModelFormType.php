<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\LlmModel;
use App\Enum\ModelKind;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<\App\Entity\LlmModel>
 */
final class ModelFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('modelName', TextType::class, ['label' => 'Modellname beim Anbieter', 'empty_data' => '', 'help' => 'Exakt wie in der API des Anbieters, z. B. "gpt-4o-mini", "claude-sonnet-4-5", "llama3.1:8b", "nomic-embed-text".'])
            ->add('label', TextType::class, ['label' => 'Anzeigename', 'empty_data' => ''])
            ->add('kind', EnumType::class, ['label' => 'Art', 'class' => ModelKind::class, 'choice_label' => static fn (ModelKind $k): string => $k->label()])
            ->add('maxOutputTokens', IntegerType::class, ['label' => 'Standard-Antwortlimit (Tokens)', 'required' => false])
            ->add('defaultTemperature', NumberType::class, ['label' => 'Standard-Temperatur', 'required' => false, 'scale' => 2])
            ->add('inputPricePerMillion', NumberType::class, ['label' => 'Preis Eingabe je 1 Mio. Tokens (für Kostenschätzung)', 'required' => false, 'scale' => 4])
            ->add('outputPricePerMillion', NumberType::class, ['label' => 'Preis Ausgabe je 1 Mio. Tokens', 'required' => false, 'scale' => 4])
            ->add('supportsToolCalling', CheckboxType::class, ['label' => 'Unterstützt Werkzeug-Aufrufe (Tool Calling)', 'required' => false, 'help' => 'Nur aktivieren, wenn der Anbieter diese Fähigkeit für das Modell dokumentiert. Für dem Katalog unbekannte Modelle ist die Fähigkeit andernfalls deaktiviert.'])
            ->add('enabled', CheckboxType::class, ['label' => 'Aktiv', 'required' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => LlmModel::class]);
    }
}

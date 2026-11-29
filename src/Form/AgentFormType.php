<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\Agent;
use App\Entity\KnowledgeBase;
use App\Entity\LlmModel;
use App\Entity\OrgUnit;
use App\Tool\ToolRegistry;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Form-based agent builder. All selectable entities are passed in pre-filtered by the
 * controller (tenant + permission scope); the form never queries on its own.
 *
 * @extends AbstractType<\App\Entity\Agent>
 */
final class AgentFormType extends AbstractType
{
    public function __construct(private readonly ToolRegistry $tools)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $toolChoices = [];
        foreach ($this->tools->all() as $tool) {
            $label = $tool->getLabel().($tool->hasExternalEffect() ? ' (externe Wirkung, Freigabe nötig)' : '');
            $toolChoices[$label] = $tool->getName();
        }

        $builder
            ->add('name', TextType::class, ['label' => 'Name', 'empty_data' => ''])
            ->add('slug', TextType::class, [
                'label' => 'Kürzel',
                'empty_data' => '',
                'disabled' => !$options['is_new'],
                'help' => 'Eindeutige technische Kennung (z. B. "it-support"). Wird für Kommunikationsregeln verwendet und ist danach nicht mehr änderbar.',
            ])
            ->add('description', TextareaType::class, ['label' => 'Beschreibung (für Nutzer sichtbar)', 'required' => false, 'attr' => ['rows' => 2]])
            ->add('orgUnit', EntityType::class, [
                'label' => 'Verantwortliche Organisationseinheit',
                'class' => OrgUnit::class,
                'choices' => $options['units'],
                'choice_label' => static fn (OrgUnit $u): string => $u->getPath(),
            ])
            ->add('chatModel', EntityType::class, [
                'label' => 'Chat-Modell',
                'class' => LlmModel::class,
                'choices' => $options['models'],
                'choice_label' => static fn (LlmModel $m): string => $m->getLabel().' – '.$m->getProvider()->getName().($m->getProvider()->isApproved() ? '' : ' (Provider nicht freigegeben)'),
                'required' => false,
                'placeholder' => '– bitte wählen –',
            ])
            ->add('systemPrompt', TextareaType::class, [
                'label' => 'Systemanweisung',
                'empty_data' => '',
                'attr' => ['rows' => 10],
                'help' => 'Rolle, Aufgaben, Tonalität und Grenzen des Agenten. Plattform-Leitplanken werden zusätzlich immer vorangestellt.',
            ])
            ->add('temperature', NumberType::class, ['label' => 'Temperatur (0–2)', 'required' => false, 'scale' => 2, 'html5' => true, 'attr' => ['step' => '0.1', 'min' => 0, 'max' => 2]])
            ->add('maxOutputTokens', IntegerType::class, ['label' => 'Maximale Antwortlänge (Tokens)', 'required' => false])
            ->add('knowledgeBases', EntityType::class, [
                'label' => 'Wissensdatenbanken',
                'class' => KnowledgeBase::class,
                'choices' => $options['knowledge_bases'],
                'choice_label' => 'name',
                'multiple' => true,
                'expanded' => true,
                'required' => false,
                'help' => 'Bei jeder Anfrage gelten die Leserechte des fragenden Nutzers – der Agent sieht nie mehr als der Nutzer.',
            ])
            ->add('retrievalTopK', IntegerType::class, ['label' => 'Anzahl Wissensauszüge pro Anfrage', 'empty_data' => '5', 'attr' => ['min' => 1, 'max' => 20]])
            ->add('tools', ChoiceType::class, [
                'label' => 'Werkzeuge',
                'choices' => $toolChoices,
                'multiple' => true,
                'expanded' => true,
                'required' => false,
            ])
            ->add('maxToolIterations', IntegerType::class, ['label' => 'Maximale Werkzeugaufrufe pro Antwort', 'empty_data' => '3', 'attr' => ['min' => 0, 'max' => 10]])
            ->add('monthlyTokenLimit', IntegerType::class, ['label' => 'Monatliches Token-Limit (leer = unbegrenzt)', 'required' => false])
            ->add('visibleUnits', EntityType::class, [
                'label' => 'Sichtbar für Organisationseinheiten',
                'class' => OrgUnit::class,
                'choices' => $options['all_units'],
                'choice_label' => static fn (OrgUnit $u): string => $u->getPath(),
                'multiple' => true,
                'expanded' => true,
                'required' => false,
                'help' => 'Leer = für alle Mitarbeitenden des Unternehmens. Unterheiten sind jeweils eingeschlossen.',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => Agent::class,
            'is_new' => false,
        ]);
        $resolver->setRequired(['units', 'all_units', 'models', 'knowledge_bases']);
        $resolver->setAllowedTypes('units', 'array');
        $resolver->setAllowedTypes('all_units', 'array');
        $resolver->setAllowedTypes('models', 'array');
        $resolver->setAllowedTypes('knowledge_bases', 'array');
        $resolver->setAllowedTypes('is_new', 'bool');
    }
}

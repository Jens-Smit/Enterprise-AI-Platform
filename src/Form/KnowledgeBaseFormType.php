<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\KnowledgeBase;
use App\Entity\LlmModel;
use App\Entity\OrgUnit;
use App\Enum\DataCategory;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<\App\Entity\KnowledgeBase>
 */
final class KnowledgeBaseFormType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, ['label' => 'Name', 'empty_data' => ''])
            ->add('description', TextareaType::class, ['label' => 'Beschreibung', 'required' => false, 'attr' => ['rows' => 2]])
            ->add('scopeUnit', EntityType::class, [
                'label' => 'Zuständige Organisationseinheit',
                'class' => OrgUnit::class,
                'choices' => $options['scope_units'],
                'choice_label' => static fn (OrgUnit $u): string => $u->getPath(),
                'required' => !$options['allow_tenant_scope'],
                'placeholder' => $options['allow_tenant_scope'] ? 'Gesamtes Unternehmen (alle lesen)' : false,
                'help' => 'Mitglieder dieser Einheit und ihrer Untereinheiten dürfen lesen; Verwaltung durch Berechtigte dieser Einheit.',
            ])
            ->add('readerUnits', EntityType::class, [
                'label' => 'Zusätzliche lesende Einheiten',
                'class' => OrgUnit::class,
                'choices' => $options['all_units'],
                'choice_label' => static fn (OrgUnit $u): string => $u->getPath(),
                'multiple' => true,
                'expanded' => true,
                'required' => false,
            ])
            ->add('dataCategory', EnumType::class, [
                'label' => 'Einstufung der Inhalte',
                'class' => DataCategory::class,
                'choice_label' => static fn (DataCategory $c): string => $c->label(),
                'help' => 'Höchste Datenkategorie, die in dieser Wissensdatenbank vorkommt. Bei "Personenbezogen" oder "Vertraulich" dürfen nur Provider mit Freigabe für personenbezogene Daten die Inhalte indizieren oder in Antworten verarbeiten.',
            ])
            ->add('embeddingModel', EntityType::class, [
                'label' => 'Embedding-Modell (semantische Suche)',
                'class' => LlmModel::class,
                'choices' => $options['embedding_models'],
                'choice_label' => static fn (LlmModel $m): string => $m->getLabel().' – '.$m->getProvider()->getName(),
                'required' => false,
                'placeholder' => 'Keines – nur Volltextsuche',
                'help' => 'Ohne Embedding-Modell wird ausschließlich die PostgreSQL-Volltextsuche verwendet. Ein Wechsel indiziert alle Dokumente neu.',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => KnowledgeBase::class, 'allow_tenant_scope' => false]);
        $resolver->setRequired(['scope_units', 'all_units', 'embedding_models']);
        $resolver->setAllowedTypes('allow_tenant_scope', 'bool');
    }
}

<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\Agent;
use App\Entity\CommunicationRule;
use App\Entity\OrgUnit;
use App\Enum\DataCategory;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\DateTimeType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * @extends AbstractType<\App\Entity\CommunicationRule>
 */
final class CommunicationRuleType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $agentLabel = static fn (Agent $a): string => $a->getName().' ('.$a->getSlug().')';
        $builder
            ->add('sourceAgent', EntityType::class, [
                'label' => 'Anfragender Agent',
                'class' => Agent::class,
                'choices' => $options['agents'],
                'choice_label' => $agentLabel,
                'required' => false,
                'placeholder' => '– stattdessen Einheit wählen –',
            ])
            ->add('sourceUnit', EntityType::class, [
                'label' => 'oder: alle Agenten der Einheit (inkl. Untereinheiten)',
                'class' => OrgUnit::class,
                'choices' => $options['units'],
                'choice_label' => static fn (OrgUnit $u): string => $u->getPath(),
                'required' => false,
                'placeholder' => '–',
            ])
            ->add('targetAgent', EntityType::class, [
                'label' => 'Angefragter Agent',
                'class' => Agent::class,
                'choices' => $options['agents'],
                'choice_label' => $agentLabel,
            ])
            ->add('purpose', TextareaType::class, ['label' => 'Zweck (Pflicht, wird protokolliert)', 'empty_data' => '', 'attr' => ['rows' => 2]])
            ->add('allowedCategories', EnumType::class, [
                'label' => 'Erlaubte Datenkategorien',
                'class' => DataCategory::class,
                'multiple' => true,
                'expanded' => true,
                'choice_label' => static fn (DataCategory $c): string => $c->label(),
                'constraints' => [new Assert\Count(min: 1, minMessage: 'Mindestens eine Datenkategorie wählen.')],
            ])
            ->add('requiresApproval', CheckboxType::class, ['label' => 'Jede Anfrage benötigt eine menschliche Freigabe', 'required' => false])
            ->add('logContent', CheckboxType::class, ['label' => 'Inhalte von Anfrage und Antwort protokollieren', 'required' => false, 'help' => 'Ohne diese Option werden nur Metadaten und ein Hash gespeichert.'])
            ->add('validUntil', DateTimeType::class, ['label' => 'Gültig bis (optional)', 'required' => false, 'widget' => 'single_text', 'input' => 'datetime_immutable'])
            ->add('enabled', CheckboxType::class, ['label' => 'Regel aktiv', 'required' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => CommunicationRule::class,
            'constraints' => [new Assert\Callback(static function (CommunicationRule $rule, ExecutionContextInterface $context): void {
                if ((null === $rule->getSourceAgent()) === (null === $rule->getSourceUnit())) {
                    $context->buildViolation('Bitte genau eines wählen: anfragenden Agenten oder anfragende Einheit.')->atPath('sourceAgent')->addViolation();
                }
                if (null !== $rule->getSourceAgent() && $rule->getSourceAgent()->getId()->equals($rule->getTargetAgent()->getId())) {
                    $context->buildViolation('Ein Agent kann keine Regel für sich selbst haben.')->atPath('targetAgent')->addViolation();
                }
            })],
        ]);
        $resolver->setRequired(['agents', 'units']);
    }
}

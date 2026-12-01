<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\Tenant;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\CallbackTransformer;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\TimezoneType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * @extends AbstractType<\App\Entity\Tenant>
 */
final class TenantSettingsType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('name', TextType::class, ['label' => 'Unternehmensname', 'empty_data' => ''])
            ->add('timezone', TimezoneType::class, ['label' => 'Zeitzone (Monatsgrenzen für Budgets)'])
            ->add('chatRetentionDays', IntegerType::class, ['label' => 'Aufbewahrung von Chats (Tage, leer = unbegrenzt)', 'required' => false, 'help' => 'Ältere Gespräche werden durch den Wartungsjob automatisch gelöscht.'])
            ->add('monthlyTokenBudget', IntegerType::class, ['label' => 'Monatliches Token-Budget des Unternehmens (leer = unbegrenzt)', 'required' => false])
            ->add('mfaRequiredForAll', CheckboxType::class, ['label' => 'Zwei-Faktor-Anmeldung für alle Benutzer verpflichtend', 'required' => false, 'help' => 'Für administrative Rollen ist MFA immer Pflicht.'])
            ->add('fourEyesApproval', CheckboxType::class, ['label' => 'Vier-Augen-Prinzip bei Agentenfreigaben', 'required' => false, 'help' => 'Wer einen Agenten zuletzt bearbeitet oder eingereicht hat, darf ihn nicht selbst freigeben.'])
            ->add('allowedEmailDomains', TextareaType::class, [
                'label' => 'Erlaubte Empfänger-Domains für E-Mails von Agenten',
                'required' => false,
                'attr' => ['rows' => 3],
                'help' => 'Eine Domain pro Zeile (z. B. "beispiel.de"). Leer = Werkzeug "E-Mail senden" ist gesperrt. Jede E-Mail benötigt zusätzlich eine menschliche Freigabe.',
                'constraints' => [new Assert\Callback(static function (mixed $value, \Symfony\Component\Validator\Context\ExecutionContextInterface $context): void {
                    foreach (\is_array($value) ? $value : [] as $domain) {
                        if (!\is_string($domain) || !preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/', $domain)) {
                            $context->addViolation(\sprintf('"%s" ist keine gültige Domain.', \is_string($domain) ? $domain : '?'));
                        }
                    }
                })],
            ]);
        $builder->get('allowedEmailDomains')->addModelTransformer(new CallbackTransformer(
            static fn (?array $domains): string => implode("\n", $domains ?? []),
            static fn (?string $text): array => array_values(array_filter(array_map(static fn (string $l): string => strtolower(trim($l)), preg_split('/[\s,;]+/', (string) $text) ?: []))),
        ));
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => Tenant::class]);
    }
}

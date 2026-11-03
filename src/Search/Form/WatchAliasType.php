<?php

declare(strict_types=1);

namespace App\Search\Form;

use App\Search\Entity\WatchAlias;
use App\Workspace\Entity\Workspace;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class WatchAliasType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('expression', TextType::class, ['label' => 'Ключевое слово'])
            ->add('exactMatch', CheckboxType::class, ['label' => 'Точное совпадение', 'required' => false, 'help' => 'Без флажка учитываются формы русских слов. С флажком ищется подстрока без учёта регистра и пунктуации.'])
            ->add('active', CheckboxType::class, ['label' => 'Ключевое слово включено', 'required' => false])
            ->add('subscription', SubscriptionType::class, ['label' => 'Где искать', 'workspace' => $options['workspace'],
                'help' => 'Привязки суммируются без повторов. Если ничего не выбрать, поиск этого ключевого слова не выполняется.']);
    }
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => WatchAlias::class]);
        $resolver->setRequired('workspace')->setAllowedTypes('workspace', Workspace::class);
    }
}

<?php

declare(strict_types=1);

namespace App\Search\Form;

use App\Search\Entity\SearchSubscription;
use App\Sources\Entity\SourceGroup;
use App\Sources\Entity\UserSource;
use App\Workspace\Entity\Workspace;
use Doctrine\ORM\EntityRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class SubscriptionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('allSources', CheckboxType::class, ['label' => 'Все мои источники, включая добавленные позднее', 'required' => false])
            ->add('sources', EntityType::class, ['class' => UserSource::class, 'label' => 'Отдельные источники', 'choice_label' => 'name', 'multiple' => true, 'required' => false, 'by_reference' => false,
                'query_builder' => fn (EntityRepository $repo) => $repo->createQueryBuilder('s')->join('s.source', 'technical')->addSelect('technical')->where('s.workspace = :workspace')->setParameter('workspace', $options['workspace'])->orderBy('s.id', 'DESC')])
            ->add('groups', EntityType::class, ['class' => SourceGroup::class, 'label' => 'Группы источников', 'choice_label' => 'name', 'multiple' => true, 'required' => false, 'by_reference' => false,
                'query_builder' => fn (EntityRepository $repo) => $repo->createQueryBuilder('g')->where('g.workspace = :workspace')->setParameter('workspace', $options['workspace'])->orderBy('g.name', 'ASC')]);
    }
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => SearchSubscription::class]);
        $resolver->setRequired('workspace')->setAllowedTypes('workspace', Workspace::class);
    }
}

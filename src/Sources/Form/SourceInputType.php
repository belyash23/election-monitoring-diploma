<?php

declare(strict_types=1);

namespace App\Sources\Form;

use App\Sources\Entity\SourceGroup;
use App\Workspace\Entity\Workspace;
use Doctrine\ORM\EntityRepository;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class SourceInputType extends AbstractType
{
    public function __construct(private \App\Sources\Service\SourceTagCatalog $tags) {}
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('url', TextType::class, ['label' => 'URL сообщества', 'disabled' => $options['editing'], 'help' => 'Например, https://vk.com/club123. Ссылка будет проверена через VK перед началом мониторинга.'])
            ->add('name', TextType::class, ['label' => 'Название', 'required' => false, 'empty_data' => '', 'help' => 'Необязательно. Это название видно только в вашем реестре.'])
            ->add('type', TextType::class, ['label' => 'Тип', 'required' => false, 'empty_data' => '', 'attr' => ['maxlength' => 120], 'help' => 'Произвольное название: например, газета или общественный центр.'])
            ->add('tags', TextType::class, ['label' => 'Теги', 'required' => false, 'empty_data' => '', 'attr' => ['data-tags' => 'true', 'data-options' => json_encode($this->tags->choices($options['workspace']->getId()), JSON_THROW_ON_ERROR)], 'help' => 'Выберите теги или введите название, чтобы создать новый.'])
            ->add('monitoringEnabled', CheckboxType::class, ['label' => 'Мониторинг включён', 'required' => false])
            ->add('groups', EntityType::class, ['label' => 'Группы источников', 'class' => SourceGroup::class, 'choice_label' => 'name', 'multiple' => true, 'required' => false,
                'query_builder' => fn (EntityRepository $repo) => $repo->createQueryBuilder('g')->where('g.workspace = :workspace')->setParameter('workspace', $options['workspace'])->orderBy('g.name', 'ASC'),
                'help' => 'Можно выбрать несколько групп. Их ключевые слова применяются автоматически.']);
    }
    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => SourceInput::class, 'editing' => false]);
        $resolver->setRequired('workspace')->setAllowedTypes('workspace', Workspace::class);
    }
}

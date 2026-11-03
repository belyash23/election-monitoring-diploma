<?php

declare(strict_types=1);
namespace App\Shared\Form;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\TimezoneType;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class TimezoneChoiceType extends AbstractType
{
    public function getParent(): string { return TimezoneType::class; }
    public function configureOptions(OptionsResolver $resolver): void
    {
        $names = ['Europe/Kaliningrad'=>'Калининград','Europe/Moscow'=>'Москва','Europe/Samara'=>'Самара','Europe/Volgograd'=>'Волгоград','Asia/Yekaterinburg'=>'Екатеринбург','Asia/Omsk'=>'Омск','Asia/Novosibirsk'=>'Новосибирск','Asia/Krasnoyarsk'=>'Красноярск','Asia/Irkutsk'=>'Иркутск','Asia/Yakutsk'=>'Якутск','Asia/Vladivostok'=>'Владивосток','Asia/Magadan'=>'Магадан','Asia/Kamchatka'=>'Камчатка','Europe/Berlin'=>'Берлин','UTC'=>'Всемирное время'];
        $resolver->setDefault('choice_label', static function (string $zone) use ($names): string {
            $offset = (new \DateTimeZone($zone))->getOffset(new \DateTimeImmutable());
            return sprintf('UTC%s%02d:%02d · %s', $offset<0?'-':'+', intdiv(abs($offset),3600), intdiv(abs($offset)%3600,60), $names[$zone] ?? str_replace('_',' ',$zone));
        });
    }
}

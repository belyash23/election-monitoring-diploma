<?php

declare(strict_types=1);
namespace App\Crm\Service;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
final class FeedPreferences
{
    public const COLUMNS = ['title'=>'Материал','status'=>'Статус','results'=>'Результат проверки','text'=>'Текст','sources'=>'Источники','entities'=>'Субъект','keywords'=>'Ключевые слова','found_at'=>'Найдено','published_at'=>'Дата публикации','edited_at'=>'Дата изменения','member_count'=>'Публикаций','availability'=>'Доступность','notes'=>'Заметки','actions'=>'Действия'];
    public const SORTS = ['found_at','published_at','edited_at','id','title','sources','member_count','status'];
    public const SIZES = [10,25,30,50,100];
    public function __construct(private Connection $db) {}
    public function defaults(): array
    {
        $columns=[];
        foreach (self::COLUMNS as $key=>$label) { $columns[]=['key'=>$key,'visible'=>!in_array($key,['keywords','notes','availability'],true),'width'=>match($key){'text'=>360,'title','sources','entities','results'=>220,'actions'=>120,default=>170}]; }
        return ['columns'=>$columns,'sort'=>'found_at','direction'=>'desc','page_size'=>30];
    }
    public function validate(array $data): array
    {
        if (!in_array($data['sort']??null,self::SORTS,true) || !in_array($data['direction']??null,['asc','desc'],true) || !in_array($data['page_size']??null,self::SIZES,true)) { throw new BadRequestHttpException('Некорректные параметры таблицы.'); }
        if (!is_array($data['columns']??null)) { throw new BadRequestHttpException('Некорректные колонки.'); }
        $keys=[]; $visible=0;
        foreach ($data['columns']??[] as $column) {
            if (!is_array($column)) { throw new BadRequestHttpException('Некорректные колонки.'); }
            $key=$column['key']??'';
            if (!is_string($key) || !isset(self::COLUMNS[$key]) || isset($keys[$key]) || !is_int($column['width']??null) || $column['width']<90 || $column['width']>900 || !is_bool($column['visible']??null)) { throw new BadRequestHttpException('Некорректные колонки.'); }
            $keys[$key]=true; $visible+=(int)$column['visible'];
        }
        if (count($keys)!==count(self::COLUMNS) || !$visible) { throw new BadRequestHttpException('Выберите хотя бы одну колонку.'); }
        return array_intersect_key($data,$this->defaults());
    }
    public function get(int $user): array
    {
        $stored=json_decode($this->db->fetchOne('SELECT feed_preferences FROM users WHERE id=:id',['id'=>$user])?:'{}',true);
        if (!is_array($stored)) { return $this->defaults(); }
        if (isset($stored['columns']) && is_array($stored['columns'])) {
            // Add new columns without discarding saved order, visibility, widths, or sorting.
            $missing=array_column($this->defaults()['columns'],null,'key');
            foreach ($stored['columns'] as $column) {
                if (!is_array($column) || !is_string($column['key']??null)) { return $this->defaults(); }
                unset($missing[$column['key']]);
            }
            $stored['columns']=array_merge($stored['columns'],array_values($missing));
        }
        try { return $this->validate(array_replace($this->defaults(),$stored)); }
        catch (BadRequestHttpException) { return $this->defaults(); }
    }
    public function save(int $user, array $data): void
    {
        $data=$this->validate($data);
        $this->db->executeStatement('UPDATE users SET feed_preferences=:data WHERE id=:id',['data'=>json_encode($data,JSON_THROW_ON_ERROR),'id'=>$user]);
    }
    public function effective(int $user, array $input): array
    {
        $data=$this->get($user);
        foreach (['sort','direction','page_size'] as $key) { if (isset($input[$key])) { if (!is_scalar($input[$key])) { throw new BadRequestHttpException(); } $data[$key]=$key==='page_size'?(int)$input[$key]:(string)$input[$key]; } }
        return $this->validate($data);
    }
}

<?php

declare(strict_types=1);

namespace App\Sources\Service;

use App\Shared\Text\TextKey;
use App\Sources\Entity\ImportRun;
use App\Sources\Form\SourceInput;
use App\Workspace\Entity\Workspace;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Validator\Exception\ValidationFailedException;

final class SourceCsvImporter
{
    public const MAX_BYTES = 5 * 1024 * 1024;
    public const MAX_ROWS = 5000;

    public function __construct(private SourceRegistry $registry, private EntityManagerInterface $em) {}

    public function import(Workspace $workspace, string $path): ImportRun
    {
        if (!is_file($path) || filesize($path) > self::MAX_BYTES) { throw new \InvalidArgumentException('Размер CSV не должен превышать 5 МиБ.'); }
        $stream = fopen($path, 'rb');
        if ($stream === false) { throw new \InvalidArgumentException('Не удалось прочитать CSV.'); }
        try {
            $first = fgets($stream);
            if ($first === false || !mb_check_encoding($first, 'UTF-8')) { throw new \InvalidArgumentException('CSV должен быть непустым файлом в UTF-8.'); }
            $first = preg_replace('/^\xEF\xBB\xBF/', '', $first);
            $delimiter = count(str_getcsv($first, ';', '"', '')) > count(str_getcsv($first, ',', '"', '')) ? ';' : ',';
            $headers = array_map(static fn (string $cell) => strtolower(trim($cell)), str_getcsv($first, $delimiter, '"', ''));
            $required = ['url'];
            if (count(array_unique($headers)) !== count($headers) || array_diff($required, $headers) || array_diff($headers, [...$required, 'name', 'type', 'tags'])) {
                throw new \InvalidArgumentException('Обязательный столбец CSV: url; необязательные: type,tags,name. Разделитель — запятая или точка с запятой.');
            }
            $run = new ImportRun($workspace);
            $row = 1;
            $records = 0;
            while (($cells = fgetcsv($stream, null, $delimiter, '"', '')) !== false) {
                ++$row;
                if ($cells === [null]) { continue; }
                if (++$records > self::MAX_ROWS) { $run->addError($row, 'Достигнут лимит 5000 записей; запись пропущена.'); continue; }
                if (count($cells) !== count($headers)) { $run->addError($row, 'Число полей не совпадает с заголовком.'); continue; }
                if (!mb_check_encoding(implode('', $cells), 'UTF-8')) { $run->addError($row, 'Запись содержит некорректный UTF-8.'); continue; }
                $values = array_combine($headers, array_map('trim', $cells));
                $input = new SourceInput();
                $input->url = $values['url']; $input->type = $values['type'] ?? '';
                $input->tags = $values['tags'] ?? ''; $input->name = $values['name'] ?? '';
                try {
                    if ($this->registry->add($workspace, $input)) { $run->addSuccess(); } else { $run->addDuplicate(); }
                } catch (ValidationFailedException $exception) {
                    $messages = [];
                    foreach ($exception->getViolations() as $violation) { $messages[] = $violation->getPropertyPath().': '.$violation->getMessage(); }
                    $run->addError($row, implode(' ', array_unique($messages)));
                } catch (\InvalidArgumentException $exception) { $run->addError($row, $exception->getMessage()); }
            }
            $this->em->persist($run);
            $this->em->flush();
            return $run;
        } finally { fclose($stream); }
    }
}

<?php

namespace App\Services\Feeds;

final class RussianCatalogMorphology
{
    /** @var array<string,list<string>>|null */
    private ?array $forms = null;

    public function containsTerm(string $title, string $term): bool
    {
        $title = str_replace('ё', 'е', mb_strtolower($title));
        $term = str_replace('ё', 'е', mb_strtolower($term));
        if (preg_match('~(?<![\pL\pN])'.preg_quote($term, '~').'(?![\pL\pN])~u', $title)) {
            return true;
        }
        if (preg_match('~(?<!\pL)(?:без|нет|не|вместо)(?!\pL)~iu', $title)) {
            return false;
        }

        $this->forms ??= json_decode(
            file_get_contents(resource_path('catalog-title-forms-ru.json')), true, flags: JSON_THROW_ON_ERROR
        )['forms'];
        $patterns = array_map(static fn (string $form): string => preg_quote($form, '~'), $this->forms[$term] ?? []);
        $equivalent = match ($term) {
            'шелк' => 'шелков(?:ый|ая|ое|ые|ого|ой|ых|ыми|ым)',
            'футболка с принтом' => 'футболка с (?:длинным|коротким) рукавом и принтом',
            'шерсть' => 'шерстян(?:ой|ая|ое|ые)',
            'лиоцелл' => 'лиоцелл(?:а|ом|е)',
            'твил', 'флис' => $term.'(?:а|ов(?:ый|ая|ое|ые))',
            default => null,
        };
        if ($equivalent !== null) {
            $patterns[] = $equivalent;
        }

        return $patterns && preg_match('~(?<![\pL\pN])(?:'.implode('|', $patterns).')(?![\pL\pN])~u', $title);
    }
}

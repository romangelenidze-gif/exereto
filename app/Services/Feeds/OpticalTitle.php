<?php

namespace App\Services\Feeds;

final readonly class OpticalTitle
{
    private function __construct(
        private string $source,
        private string $series,
        private string $block,
        private string $model,
        private int $echoOffset,
    ) {}

    public static function parse(string $source, string $brand): ?self
    {
        if ($brand === '') {
            return null;
        }
        $quoted = preg_quote($brand, '~');
        $pattern = '~\A'.$quoted.'\s+(?:(?:ΠΟΛΩΤΙΚΑ )?ΓΥΑΛΙΑ ΗΛΙΟΥ|ΣΚΕΛΕΤΟΣ ΟΡΑΣΕΩΣ)\s+'.$quoted.'\s+'
            .'(?<series>(?:[A-Z]+ )*)(?<block>(?<model>(?:[A-Z]+ ){0,4}(?=[A-Z0-9]*\d)[A-Z0-9]{2,}(?:/[A-Z0-9]+)?) [A-Z0-9]+(?:/[A-Z0-9]+)? (?:\d{4}|ONE SIZE))'
            .' (?<echo>\k<model>)(?:\s+\p{Greek}+)*\z~u';
        if (! preg_match($pattern, $source, $matches, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        return new self($source, trim($matches['series'][0]), $matches['block'][0], $matches['model'][0], $matches['echo'][1]);
    }

    public function intact(string $title): bool
    {
        if (str_contains($this->source, ' ΠΟΛΩΤΙΚΑ ΓΥΑΛΙΑ ΗΛΙΟΥ ')
            && ! preg_match('~\b(?:поляризационные солнцезащитные очки|პოლარიზებული მზის სათვალე|polari[sz]ed sunglasses)\b~iu', $title)) {
            return false;
        }

        return preg_match_all('~(?<!\S)'.preg_quote($this->block, '~').'(?!\S)~u', $title) === 1
            && ($this->series === '' || preg_match('~(?<!\S)'.preg_quote($this->series, '~').'(?!\S)~u', $title));
    }

    public function comparisonSource(string $title): string
    {
        if (! $this->intact($title) || preg_match_all('~(?<![\pL\pN])'.preg_quote($this->model, '~').'(?![\pL\pN])~u', $title) !== 1) {
            return $this->source;
        }

        return substr_replace($this->source, '', $this->echoOffset - 1, strlen($this->model) + 1);
    }

    public function withoutSizeLabel(string $title): string
    {
        return str_replace($this->block, str_replace(' ONE SIZE', '', $this->block), $title);
    }

    public function agreeColor(string $title): string
    {
        if (! preg_match('~\b(оправа для очков|солнцезащитные очки)\b~iu', $title, $noun)
            || ! preg_match('~ '.preg_quote($this->block, '~').' ([\p{Cyrillic}-]+)\z~u', $title, $color)) {
            return $title;
        }
        $masked = str_repeat('|', strlen($title) - strlen($color[1])).$color[1];

        return RussianTitleAgreement::apply($title, $masked, $noun[1]) ?? $title;
    }
}

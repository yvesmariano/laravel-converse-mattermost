<?php

declare(strict_types=1);

namespace YvesMariano\ConverseMattermost;

use Laravel\Converse\Cards\ActionElement;
use Laravel\Converse\Cards\ActionRenderer;
use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\CardElement;
use Laravel\Converse\Cards\CardRenderer as CardRendererContract;
use Laravel\Converse\Cards\Divider;
use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\Image;
use Laravel\Converse\Cards\Link;
use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Cards\Option;
use Laravel\Converse\Cards\RadioSelect;
use Laravel\Converse\Cards\Section;
use Laravel\Converse\Cards\Select;
use Laravel\Converse\Cards\Table;
use Laravel\Converse\Cards\Text;

/**
 * Renders cards as Markdown. Buttons become a list of labels, because the
 * gateway does not relay clicks on interactive messages.
 *
 * @implements CardRendererContract<string>
 * @implements ActionRenderer<string>
 */
class CardRenderer implements ActionRenderer, CardRendererContract
{
    public static function render(Card $card): string
    {
        $card->validate();

        if (is_string($raw = $card->raw()['mattermost']['message'] ?? null)) {
            return $raw;
        }

        $renderer = new self;

        $blocks = [
            $card->title() === null ? '' : '**'.self::escape($card->title()).'**',
            $card->subtitle() === null ? '' : '_'.self::escape($card->subtitle()).'_',
            ...$card->children()->map(fn (CardElement $element): string => $element->renderWith($renderer))->all(),
        ];

        return self::join($blocks) ?: self::escape($card->fallbackText());
    }

    public function renderText(Text $text): string
    {
        return $text->isRaw() ? $text->text() : self::escape($text->text());
    }

    public function renderImage(Image $image): string
    {
        return '!'.self::link($image->alt() ?? '', $image->url());
    }

    public function renderDivider(Divider $divider): string
    {
        return '---';
    }

    public function renderLink(Link $link): string
    {
        return self::link($link->label(), $link->url());
    }

    public function renderFields(Fields $fields): string
    {
        return $fields->children()
            ->map(fn (Field $field): string => '- **'.self::escape($field->label()).':** '.self::escape($field->value()))
            ->implode("\n");
    }

    public function renderTable(Table $table): string
    {
        $rows = $table->rows()
            ->map(self::row(...))
            ->prepend('|'.str_repeat(' --- |', count($table->headers())))
            ->prepend(self::row($table->headers()))
            ->implode("\n");

        return $table->caption() === null ? $rows : $rows."\n\n_".self::escape($table->caption()).'_';
    }

    public function renderSection(Section $section): string
    {
        return self::join($section->children()->map(fn (CardElement $element): string => $element->renderWith($this))->all());
    }

    public function renderActions(Actions $actions): string
    {
        return $actions->children()->map(fn (ActionElement $action): string => $action->renderWith($this))->implode("\n");
    }

    public function renderButton(Button $button): string
    {
        return '- **'.self::escape($button->label()).'**';
    }

    public function renderLinkButton(LinkButton $button): string
    {
        return '- '.self::link($button->label(), $button->url());
    }

    public function renderSelect(Select $select): string
    {
        $prefix = $select->label() === null ? '' : self::escape($select->label()).': ';

        return $select->options()
            ->map(fn (Option $option): string => '- **'.$prefix.self::escape($option->label()).'**')
            ->implode("\n");
    }

    public function renderRadioSelect(RadioSelect $select): string
    {
        return $this->renderSelect($select);
    }

    /**
     * @param  array<int, string>  $blocks
     */
    protected static function join(array $blocks): string
    {
        return implode("\n\n", array_filter($blocks, fn (string $block): bool => $block !== ''));
    }

    /**
     * @param  array<int, string>  $cells
     */
    protected static function row(array $cells): string
    {
        return '| '.implode(' | ', array_map(
            fn (string $cell): string => str_replace(['|', "\r\n", "\n"], ['\|', ' ', ' '], self::escape($cell)),
            $cells,
        )).' |';
    }

    protected static function link(string $label, string $url): string
    {
        $label = str_replace(['[', ']'], ['\[', '\]'], self::escape($label));
        $url = strtr($url, [' ' => '%20', '(' => '%28', ')' => '%29', "\n" => '%0A', "\r" => '%0D']);

        return "[{$label}]({$url})";
    }

    /**
     * Card values can come from users or models: a zero-width space keeps "@channel"
     * and usernames from notifying anyone. Code is left as is, it never notifies.
     */
    protected static function escape(string $text): string
    {
        return (string) preg_replace('/(?:(`{3,}).*?(?:\1|\z)|`[^`\n]*`)(*SKIP)(*FAIL)|(?<!\w)@(?=\w)/su', "@\u{200B}", $text);
    }
}

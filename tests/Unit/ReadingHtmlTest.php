<?php

use App\Support\ReadingHtml;

it('closes formatting tags that a truncation cuts through', function () {
    $html = '<i>Dávid királysága a családjából származó Messiás révén szilárdan áll.</i><br>Szöveg';

    expect(ReadingHtml::truncate($html, 10))->toBe('<i>Dávid kirá</i>...');
});

it('counts only visible characters when truncating', function () {
    $html = 'Válasz: <b>Hadd énekeljem</b> örökké';

    expect(ReadingHtml::truncate($html, 100))->toBe($html)
        ->and(ReadingHtml::visibleLength($html))->toBe(29);
});

it('closes tags left open in the source and strips disallowed tags', function () {
    expect(ReadingHtml::sanitize('A <b>prefáció <a href="#">link</a>'))->toBe('A <b>prefáció link</b>');
});

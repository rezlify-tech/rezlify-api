<?php

use App\Support\EventQuestions;
use Illuminate\Validation\ValidationException;

function fuQuestions(): array
{
    return EventQuestions::clean([
        ['id' => 'employed', 'label' => 'Employed?', 'type' => 'choice', 'required' => true, 'options' => ['Yes', 'No']],
        ['id' => 'worktype', 'label' => 'Nature of your work', 'type' => 'text', 'required' => true, 'show_if' => ['id' => 'employed', 'is' => 'Yes']],
    ]);
}

it('asks the follow-up only when the answer calls for it', function () {
    expect(EventQuestions::answers(fuQuestions(), ['employed' => 'No', 'worktype' => 'left over']))->toBe(['employed' => 'No']);
    expect(EventQuestions::answers(fuQuestions(), ['employed' => 'Yes', 'worktype' => 'Teaching']))->toBe(['employed' => 'Yes', 'worktype' => 'Teaching']);
    expect(fn () => EventQuestions::answers(fuQuestions(), ['employed' => 'Yes']))->toThrow(ValidationException::class);
});

it('refuses a condition that points at an answer that is not there', function () {
    expect(fn () => EventQuestions::clean([
        ['id' => 'employed', 'label' => 'Employed?', 'type' => 'choice', 'options' => ['Yes', 'No']],
        ['label' => 'Work', 'type' => 'text', 'show_if' => ['id' => 'employed', 'is' => 'Maybe']],
    ]))->toThrow(ValidationException::class);
});

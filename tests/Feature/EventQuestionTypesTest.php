<?php

use App\Support\EventQuestions;
use Illuminate\Validation\ValidationException;

it('accepts the newer question types and checks their answers', function () {
    $questions = EventQuestions::clean([
        ['label' => 'Branch', 'type' => 'dropdown', 'options' => ['Akure', 'Lagos']],
        ['label' => 'Rate us', 'type' => 'rating'],
        ['label' => 'Arrival', 'type' => 'time'],
        ['label' => 'I agree to the terms', 'type' => 'agree'],
    ]);
    [$branch, $rate, $time, $agree] = array_column($questions, 'id');

    expect($questions[3]['required'])->toBeTrue();
    expect(EventQuestions::answers($questions, [$branch => 'Akure', $rate => '5', $time => '09:30', $agree => 'Yes']))->toHaveCount(4);

    foreach ([[$agree => 'No'], [], [$agree => 'Yes', $rate => '6'], [$agree => 'Yes', $time => '25:00'], [$agree => 'Yes', $branch => 'Abuja']] as $bad) {
        expect(fn () => EventQuestions::answers($questions, $bad))->toThrow(ValidationException::class);
    }
});

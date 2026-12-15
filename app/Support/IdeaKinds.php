<?php

namespace App\Support;

/**
 * The kinds of book the AI can write from an idea, and the rules for each.
 * "style" decides how the chapters are written; "focus" and "care" are extra rules for the subject.
 */
class IdeaKinds
{
    public const TONES = ['warm', 'simple', 'professional', 'inspiring', 'playful'];

    /** Chapters in the plan and the words each chapter should have, before the author's "shorter" choice. */
    public const LENGTHS = [
        'short' => ['chapters' => 5, 'words' => 650],
        'standard' => ['chapters' => 8, 'words' => 1000],
        'long' => ['chapters' => 12, 'words' => 1200],
    ];

    public const ALL = [
        'story' => [
            'label' => 'Story or fiction',
            'style' => 'story',
            'focus' => 'A made-up story with characters, a setting, a problem and an ending.',
            'care' => '',
        ],
        'children' => [
            'label' => "Children's book",
            'style' => 'children',
            'focus' => 'A gentle story for children, with a clear and kind lesson.',
            'care' => '',
        ],
        'devotional' => [
            'label' => 'Devotional or Christian teaching',
            'style' => 'devotional',
            'focus' => 'Daily readings or teaching chapters that help the reader grow in faith.',
            'care' => '',
        ],
        'memoir' => [
            'label' => 'Memoir or life story',
            'style' => 'memoir',
            'focus' => "The author's own life story, told in the first person.",
            'care' => "Use only the events, people, places and facts the author gave in the idea. Never invent a name, a date, an event or a quotation. Where more detail would be needed and the author did not give it, keep the sentence general or leave it out.",
        ],
        'science' => [
            'label' => 'Science and technology',
            'style' => 'teach',
            'focus' => 'Explains a science or technology subject clearly, with everyday examples.',
            'care' => 'Use only well-established facts. Never invent studies, researchers, statistics or quotations. Say so when something is still debated or when you are not sure.',
        ],
        'health' => [
            'label' => 'Health, medicine and nursing',
            'style' => 'teach',
            'focus' => 'Health education for ordinary readers, or study notes for students of medicine, nursing and other health work.',
            'care' => "This is general education, not medical advice. Never diagnose, never prescribe, and never give a drug dose or a treatment plan for a person. Say when a reader should see a doctor or nurse. For nursing and clinical procedures, describe the principles in general terms and tell students to follow their school's and hospital's own protocols. Never invent studies or statistics. Include in the first chapter a short note that the book is for learning and does not replace a health professional.",
        ],
        'study' => [
            'label' => 'Study guide or exam preparation',
            'style' => 'teach',
            'focus' => 'Helps a student understand a subject and prepare for an exam.',
            'care' => "Cover the key ideas the subject usually tests, with worked examples. End each chapter with three short practice questions followed by their answers, and make sure every answer is correct. Never invent facts. Say that students should check the official syllabus of their exam.",
        ],
        'mechanics' => [
            'label' => 'Cars, machines and mechanics',
            'style' => 'guide',
            'focus' => 'Explains how cars, motorcycles, generators and other machines work, how to look after them and how to find faults.',
            'care' => "Safety comes first: warn about jacks and stands, hot engines, batteries, fuel, moving parts and electricity wherever they matter. Do not give exact torque figures, part numbers or capacities unless they are the same on all common models; tell the reader to check the owner's manual or a trusted mechanic for their own model. Say when a job should be left to a qualified mechanic.",
        ],
        'howto' => [
            'label' => 'Practical skills and how-to',
            'style' => 'guide',
            'focus' => 'Teaches a practical skill step by step: home repair, cooking, farming, sewing, crafts, computers and more.',
            'care' => 'Give steps in the order they are done, with what the reader needs before each one. Warn about real dangers. Never invent measurements or quantities that are not standard; say "about" and explain how to check.',
        ],
        'travel' => [
            'label' => 'Travel, visas and moving abroad',
            'style' => 'guide',
            'focus' => 'Helps a reader plan a trip or a move abroad: documents, booking, money, safety and settling in.',
            'care' => 'Rules, fees, waiting times and visa requirements change often and differ by passport. Never state them as fact: say what the reader must check and name the official place to check it (the immigration or government website of the country, or its embassy). Say "around" for any amount and tell the reader to confirm. Never promise that an application will be approved.',
        ],
        'abroad' => [
            'label' => 'Studying abroad and careers',
            'style' => 'guide',
            'focus' => "A step-by-step guide to studying abroad (for example a master's degree in the UK), finding scholarships, applying for jobs or building a career.",
            'care' => 'Entry requirements, deadlines, fees, scholarships and visa rules change every year. Never state them as fact: explain the steps (choosing a course, entry requirements, English tests, references, the personal statement, funding, the visa, accommodation, arrival) and say what to confirm on the official university and government websites. Say "around" for any amount. Never promise admission, a scholarship or a visa. Give examples that suit the audience.',
        ],
        'business' => [
            'label' => 'Business and money',
            'style' => 'guide',
            'focus' => 'Starting and running a small business, saving, budgeting, investing carefully and earning more.',
            'care' => 'Give general education only, not personal financial, legal or tax advice. Never promise profits or guaranteed returns, never recommend a particular investment, and say that laws and taxes differ by country and should be checked with a qualified person.',
        ],
        'selfhelp' => [
            'label' => 'Personal growth and relationships',
            'style' => 'teach',
            'focus' => 'Helps readers with habits, confidence, marriage, family, friendships, parenting or work life.',
            'care' => 'Be kind and practical. Do not claim to treat mental illness; where a problem is serious, say that the reader should talk to a trusted person or a professional. Never invent studies or statistics.',
        ],
        'other' => [
            'label' => 'Anything else',
            'style' => 'teach',
            'focus' => 'Any other subject the author wants to write about.',
            'care' => 'If the subject is factual, use only well-established facts and never invent studies, names, statistics or quotations.',
        ],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::ALL);
    }

    public static function get(string $key): array
    {
        return self::ALL[$key] ?? self::ALL['other'];
    }
}

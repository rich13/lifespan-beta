<?php

/**
 * Reflection card sentences.
 *
 * Edit the wording here. Each key is one bullet (or a title). Placeholders in
 * {curly braces} are filled when a timeline marker is chosen.
 *
 * A placeholder may be plain text ({gap}, {years}) or a link ({subject},
 * {date}, {creator}). {life} is the home, study, and work clause.
 *
 * The verbs group changes "was born" / "died" to fit the span type.
 *
 * Absolute sentences follow a calendar date. Relative sentences follow a
 * shared age: the span at that age, and you at the same age.
 */
return [
    'verbs' => [
        'creature' => [
            'began' => 'was born',
            'began_title' => 'birth',
            'ended' => 'died',
            'ended_title' => 'death',
            'during' => ' when they died, it ',
        ],
        'band' => [
            'began' => 'was formed',
            'began_title' => 'founding',
            'ended' => 'ended',
            'ended_title' => 'end',
            'during' => ' when it ended, it ',
        ],
        'place' => [
            'began' => 'was founded',
            'began_title' => 'founding',
            'ended' => 'ended',
            'ended_title' => 'end',
            'during' => ' when it ended, it ',
        ],
        'event' => [
            'began' => 'happened',
            'began_title' => 'start',
            'ended' => 'ended',
            'ended_title' => 'end',
            'during' => ' when it ended, it ',
        ],
        'book' => [
            'began' => 'was published',
            'began_title' => 'publication',
            'ended' => 'ended',
            'ended_title' => 'end',
            'during' => ' when it ended, it ',
        ],
        'release' => [
            'began' => 'was released',
            'began_title' => 'release',
            'ended' => 'ended',
            'ended_title' => 'end',
            'during' => ' when it ended, it ',
        ],
        'default' => [
            'began' => 'began',
            'began_title' => 'start',
            'ended' => 'ended',
            'ended_title' => 'end',
            'during' => ' when it ended, it ',
        ],
    ],

    // How a life is described inside a longer sentence.
    'life_residence' => 'living in ',
    'life_education' => 'studying at ',
    'life_employment' => 'working at ',
    'life_role' => 'working as ',
    'life_membership' => 'a member of ',
    'life_relationship' => 'in a relationship with ',

    // Age fragment used inside other sentences. {years} is "50 years" or "under a year".
    'age_creature_past' => 'was {years} old',
    'age_creature_present' => 'is {years} old',
    'age_creature_future' => 'will be {years} old',
    'age_span_past' => 'had existed for {years}',
    'age_span_present' => 'has existed for {years}',
    'age_span_future' => 'will have existed for {years}',

    'phrase_current_age' => 'current age',
    'phrase_age_at_death' => 'age at death',
    'phrase_age_when_you_born' => 'age when you were born',

    'absolute' => [
        // Titles
        'title_now' => 'Now',
        'title_your_birth' => 'Your birth',
        'title_at_this_date' => 'At this date',
        'title_before_you' => 'Before you were born',
        'title_after_you' => 'After you died',
        'title_subject_began' => '{name}\'s {began_title}',
        'title_subject_ended' => '{name}\'s {ended_title}',
        'title_before_subject' => 'Before {name} {began}',
        'title_after_subject' => 'After {name} {ended}',
        'title_after_same_day' => 'After {name}',
        'title_subject_at_your_age' => '{name} at your current age',
        'title_you_at_their_age' => 'You at {possessive} {phrase}',
        'title_you_and_subject' => 'You and {name} at this age',
        'title_you_past_death' => 'You past {possessive} age at death',
        'title_created' => 'Created work',

        // The span itself
        'subject_before_start' => 'This is {gap} before {subject} {began}.',
        'subject_after_end' => 'This is {gap} after {subject} {ended}.',
        'subject_after_same_day' => 'This is {gap} after {subject}.',
        'subject_would_have_been' => 'They would have been {age} old.',
        'subject_started' => 'This is when {subject} {began}.',
        'subject_age' => 'This is when {subject} {age}.',
        'subject_existed' => '{subject} {age}.',
        'subject_life' => '{subject} {age}, {life}.',
        'subject_life_on_date' => 'On {date}, {life}',
        'subject_age_on_date' => 'On {date}, {subject} {age}.',
        'subject_at_your_age_past' => 'When {subject} was your current age, it was {date}.',
        'subject_at_your_age_future' => 'When {subject} is your current age, it will be {date}.',
        'subject_died_before_age' => '{subject} died at {age} old, which was before reaching {reached}.',
        'subject_ended_before_age' => '{subject} ended after {years}, which was before reaching {reached}.',
        'you_at_their_current_age_past' => 'When you were {subject}\'s current age, it was {date}.',
        'you_at_their_current_age_future' => 'When you are {subject}\'s current age, it will be {date}.',
        'you_at_their_death_age_past' => 'When you were the same age as {subject} when they died, it was {date}.',
        'you_at_their_death_age_future' => 'When you are the same age as {subject} when they died, it will be {date}.',
        'you_at_its_end_age_past' => 'When you were the same age as {subject} when it ended, it was {date}.',
        'you_at_its_end_age_future' => 'When you are the same age as {subject} when it ended, it will be {date}.',
        'subject_age_when_you_born' => '{subject} was {age} old when you were born.',
        'subject_existed_when_you_born' => '{subject} had existed for {years} when you were born.',
        'subject_died_at' => '{subject} died at {age} old.',
        'subject_died_at_life' => '{subject} died at {age} old, {life}.',
        'subject_ended_after' => '{subject} ended after {years}.',
        'subject_ended_after_life' => '{subject} ended after {years}, {life}.',
        'subject_when_past' => 'When {subject} {age}, it was {date}.',
        'subject_when_present' => 'When {subject} {age}, it is {date}.',
        'subject_when_future' => 'When {subject} {age}, it will be {date}.',

        // You
        'before_you_were_born' => 'This was {gap} before you were born.',
        'after_you_died' => 'This is {gap} after you died.',
        'you_would_have_been' => 'You would have been {age} old.',
        'you_were_born' => 'This is when you were born.',
        'you_age_past' => 'This is when you were {years} old.',
        'you_age_present' => 'This is when you are {years} old.',
        'you_age_future' => 'This is when you will be {years} old.',
        'you_life_past' => 'You were {years} old, {life}.',
        'you_life_present' => 'You are {years} old, {life}.',
        'you_life_future' => 'You will be {years} old, {life}.',
        'you_current_age' => 'This is your current age, {years}.',
        'you_when_past' => 'When you were {years} old, it was {date}.',
        'you_when_future' => 'When you are {years} old, it will be {date}.',
        'you_died_before_this_age' => 'You died before reaching this age.',
        'you_died_before_that_age' => 'You died before reaching that age.',
        'you_same_age_at_their_birth_age_past' => 'On {date}, you were the same age as they were when you were born.',
        'you_same_age_at_their_birth_age_future' => 'On {date}, you will be the same age as they were when you were born.',
        'you_same_age_past' => 'When you were the same age, you were {years} old, {life}. That was {date}.',
        'you_same_age_present' => 'When you are the same age, you are {years} old, {life}. That is {date}.',
        'you_same_age_future' => 'When you are the same age, you will be {years} old, {life}. That will be {date}.',
        'you_same_age_plain_past' => 'When you were the same age, you were {years} old. That was {date}.',
        'you_same_age_plain_present' => 'When you are the same age, you are {years} old. That is {date}.',
        'you_same_age_plain_future' => 'When you are the same age, you will be {years} old. That will be {date}.',

        // A created work
        'created_on' => 'On {date}, {creator} created {works}.',
        'created_in' => 'In {date}, {creator} created {works}.',
        'created_on_future' => 'On {date}, {creator} will create {works}.',
        'created_in_future' => 'In {date}, {creator} will create {works}.',

        // A film the span appeared in
        'appeared_on' => 'On {date}, {creator} appeared in {works}.',
        'appeared_in' => 'In {date}, {creator} appeared in {works}.',
        'appeared_on_future' => 'On {date}, {creator} will appear in {works}.',
        'appeared_in_future' => 'In {date}, {creator} will appear in {works}.',
    ],

    'relative' => [
        // Titles
        'title_now' => 'Now',
        'title_your_birth' => 'Your birth',
        'title_at_this_date' => 'At this age',
        'title_before_you' => 'Before you were born',
        'title_after_you' => 'After you died',
        'title_subject_began' => '{name}\'s {began_title}',
        'title_subject_ended' => '{name}\'s {ended_title}',
        'title_before_subject' => 'Before {name} {began}',
        'title_after_subject' => 'After {name} {ended}',
        'title_after_same_day' => 'After {name}',
        'title_subject_at_your_age' => '{name} at your current age',
        'title_you_at_their_age' => 'You at {possessive} {phrase}',
        'title_you_and_subject' => 'You and {name} at this age',
        'title_you_past_death' => 'You past {possessive} age at death',
        'title_created' => 'Created work',

        // The span at this age
        'subject_before_start' => 'This is {gap} before {subject} {began}.',
        'subject_after_end' => '{subject} had already {ended}.',
        'subject_after_same_day' => 'This is after {subject}.',
        'subject_would_have_been' => 'They would have been {age} old.',
        'subject_started' => 'This is when {subject} {began}.',
        'subject_age' => '{subject} {age}.',
        'subject_existed' => '{subject} {age}.',
        'subject_life' => '{subject} {age}, {life}.',
        'subject_life_when_past' => 'When {subject} {age}, {life}. That was {date}.',
        'subject_life_when_present' => '{subject} {age}, {life}.',
        'subject_life_when_future' => 'When {subject} {age}, {life}. That will be {date}.',
        'subject_when_past' => 'When {subject} {age}, it was {date}.',
        'subject_when_present' => '{subject} {age}.',
        'subject_when_future' => 'When {subject} {age}, it will be {date}.',
        'subject_died_before_age' => '{subject} died at {age} old, which was before reaching {reached}.',
        'subject_ended_before_age' => '{subject} ended after {years}, which was before reaching {reached}.',
        'subject_age_when_you_born' => '{subject} was {age} old when you were born.',
        'subject_existed_when_you_born' => '{subject} had existed for {years} when you were born.',
        'subject_died_at' => '{subject} died at {age} old.',
        'subject_died_at_life' => '{subject} died at {age} old, {life}.',
        'subject_ended_after' => '{subject} ended after {years}.',
        'subject_ended_after_life' => '{subject} ended after {years}, {life}.',

        // You at this same age
        'before_you_were_born' => 'This was {gap} before you were born.',
        'after_you_died' => 'This is {gap} after you died.',
        'you_would_have_been' => 'You would have been {age} old.',
        'you_were_born' => 'This is when you were born.',
        'you_age_past' => 'You were {years} old.',
        'you_age_present' => 'You are {years} old.',
        'you_age_future' => 'You will be {years} old.',
        'you_life_past' => 'You were {years} old, {life}.',
        'you_life_present' => 'You are {years} old, {life}.',
        'you_life_future' => 'You will be {years} old, {life}.',
        'you_life_when_past' => 'When you were {years} old, {life}. That was {date}.',
        'you_life_when_present' => 'You are {years} old, {life}.',
        'you_life_when_future' => 'When you are {years} old, {life}. That will be {date}.',
        'you_current_age' => 'This is your current age, {years}.',
        'you_when_past' => 'When you were {years} old, it was {date}.',
        'you_when_present' => 'You are {years} old.',
        'you_when_future' => 'When you are {years} old, it will be {date}.',
        'you_died_before_this_age' => 'You died before reaching this age.',
        'you_died_before_that_age' => 'You died before reaching that age.',
        'you_same_age_at_their_birth_age_past' => 'When you were that age, it was {date}.',
        'you_same_age_at_their_birth_age_future' => 'When you are that age, it will be {date}.',

        // A created work at this age
        'created_at_age' => 'At {years} old, {creator} created {works}. That was {date}.',
        'created_at_age_future' => 'At {years} old, {creator} will create {works}. That will be {date}.',
        'created_at_age_life' => 'At {years} old, {creator} created {works}, {life}. That was {date}.',
        'created_at_age_life_future' => 'At {years} old, {creator} will create {works}, {life}. That will be {date}.',
        'created_after_years' => 'After {years}, {creator} created {works}. That was {date}.',
        'created_after_years_future' => 'After {years}, {creator} will create {works}. That will be {date}.',
        'created_after_years_life' => 'After {years}, {creator} created {works}, {life}. That was {date}.',
        'created_after_years_life_future' => 'After {years}, {creator} will create {works}, {life}. That will be {date}.',

        // A film the span appeared in, at this age
        'appeared_at_age' => 'At {years} old, {creator} appeared in {works}. That was {date}.',
        'appeared_at_age_future' => 'At {years} old, {creator} will appear in {works}. That will be {date}.',
        'appeared_at_age_life' => 'At {years} old, {creator} appeared in {works}, {life}. That was {date}.',
        'appeared_at_age_life_future' => 'At {years} old, {creator} will appear in {works}, {life}. That will be {date}.',
        'appeared_after_years' => 'After {years}, {creator} appeared in {works}. That was {date}.',
        'appeared_after_years_future' => 'After {years}, {creator} will appear in {works}. That will be {date}.',
        'appeared_after_years_life' => 'After {years}, {creator} appeared in {works}, {life}. That was {date}.',
        'appeared_after_years_life_future' => 'After {years}, {creator} will appear in {works}, {life}. That will be {date}.',
    ],
];

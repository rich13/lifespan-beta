<?php

/**
 * Fill-in notes template for researching a private individual.
 *
 * Magic spanner ignores comments and any sentence that still contains a
 * square-bracket placeholder.
 */
return [
    'person' => [
        'template' => <<<'TEXT'
I was born on [birth date] in [birth place].

My mother is [mother's name] and my father is [father's name].
My siblings are [sibling name and sibling other name].
My children are [children's names].

I lived at [place] from [start date] to [end date].
I also lived at [place] from [start date] to [end date].
<!-- add anything else you like -->

I studied at [primary school name] from age 5 to 11.
I studied at [secondary school name] from age 11 to 18.
I studied at [university name] from age 18 to 21.
<!-- change the ages or add other things if you went to multiple schools -->

I worked as [role] at [organisation] from [start date] to [end date].
I also worked as [role] at [organisation] from [start date] to [end date].
<!-- dates can be YYYY or MM/YYYY or DD/MM/YYYY -->

I was in a relationship with [person's name] from [start date] to [optional end date].

My friends include:
- [friend's name], who I met in [start date]
- [other friend's name], who I met in [start date]

I was a member of [band, club, or group] from [start date] to [end date].

I travelled to [place] in [year or date].

I attended [event] on [date].

I owned [a thing].
TEXT,
    ],
];

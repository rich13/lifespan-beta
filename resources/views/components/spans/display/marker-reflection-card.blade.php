@props(['span'])

@php
    $personalSpan = optional(auth()->user())->personalSpan;
    $markerReflection = null;
    if ($personalSpan && $span && $personalSpan->id !== $span->id && $personalSpan->start_year && $span->start_year) {
        $subjectBirth = $span->getExpandedStartDate();
        $viewerBirth = $personalSpan->getExpandedStartDate();
        $subjectEnd = $span->end_year ? $span->getExpandedEndDate() : null;
        $viewerEnd = $personalSpan->end_year ? $personalSpan->getExpandedEndDate() : null;
        $today = now();
        $dateParts = function ($date) {
            if (!$date) {
                return null;
            }

            return [
                'year' => $date->year,
                'month' => $date->month,
                'day' => $date->day,
            ];
        };
        $markerReflection = [
            'spanId' => (string) $span->id,
            'subject' => [
                'id' => (string) $span->id,
                'name' => $span->getDisplayTitle(),
                'type' => $span->type_id,
                'subtype' => $span->subtype,
                'state' => $span->state,
                'birth' => $dateParts($subjectBirth),
                'death' => ($subjectEnd && $subjectEnd->lte($today)) ? $dateParts($subjectEnd) : null,
                'deathPrecision' => ($subjectEnd && $subjectEnd->lte($today))
                    ? ($span->end_day ? 'day' : ($span->end_month ? 'month' : 'year'))
                    : null,
            ],
            'viewer' => [
                'id' => (string) $personalSpan->id,
                'name' => $personalSpan->getDisplayTitle(),
                'state' => $personalSpan->state,
                'birth' => $dateParts($viewerBirth),
                'death' => ($viewerEnd && $viewerEnd->lte($today)) ? $dateParts($viewerEnd) : null,
            ],
            'today' => $dateParts($today),
            'sentences' => config('reflection_sentences'),
        ];
    }
@endphp

@if($markerReflection)
    <div class="card mb-4 bg-primary-subtle" id="marker-reflection-{{ $span->id }}">
        <script type="application/json" id="marker-reflection-data-{{ $span->id }}">@json($markerReflection)</script>
        <div class="card-header bg-primary-subtle d-flex justify-content-between align-items-center gap-2">
            <h6 class="card-title mb-0">
                <i class="bi bi-symmetry-vertical me-2"></i>
                <span class="marker-reflection-title">At this date</span>
            </h6>
            <div class="btn-group btn-group-sm flex-shrink-0" role="group" aria-label="Move between milestones">
                <button type="button" class="btn btn-outline-primary marker-reflection-prev" disabled aria-label="Previous milestone">
                    <i class="bi bi-chevron-left" aria-hidden="true"></i>
                </button>
                <button type="button" class="btn btn-outline-primary marker-reflection-now" aria-label="Now">
                    <i class="bi bi-record-circle" aria-hidden="true"></i>
                </button>
                <button type="button" class="btn btn-outline-primary marker-reflection-next" disabled aria-label="Next milestone">
                    <i class="bi bi-chevron-right" aria-hidden="true"></i>
                </button>
            </div>
        </div>
        <div class="card-body" aria-live="polite">
            <ul class="marker-reflection-lines mb-0"></ul>
        </div>
    </div>

    @push('scripts')
        <script>
        $(function() {
            var $card = $('#marker-reflection-{{ $span->id }}');
            if (!$card.length) return;
            var data = JSON.parse($('#marker-reflection-data-{{ $span->id }}').text());
            var subject = data.subject;
            var viewer = data.viewer;
            var today = data.today;
            var catalogue = data.sentences || {};
            var sentences = sentencesForMode('absolute');

            function sentencesForMode(mode) {
                var set = (mode === 'relative' ? catalogue.relative : catalogue.absolute) || {};
                var merged = {};
                $.each(catalogue, function(key, value) {
                    if (key !== 'absolute' && key !== 'relative') merged[key] = value;
                });
                $.extend(merged, set);
                return merged;
            }

            function say(key, values) {
                var template = sentences[key] || catalogue[key] || (catalogue.absolute && catalogue.absolute[key]);
                if (!template) return [key];
                var parts = [];
                var pattern = /\{([a-z0-9_]+)\}/g;
                var last = 0;
                var match;
                while ((match = pattern.exec(template))) {
                    if (match.index > last) parts.push(template.slice(last, match.index));
                    var value = values ? values[match[1]] : '';
                    if (Array.isArray(value)) {
                        value.forEach(function(part) { parts.push(part); });
                    } else {
                        parts.push(value == null ? '' : value);
                    }
                    last = pattern.lastIndex;
                }
                if (last < template.length) parts.push(template.slice(last));
                return parts;
            }

            function sayText(key, values) {
                return say(key, values).map(function(part) {
                    return (part && part.html) ? '' : String(part);
                }).join('');
            }
            var months = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

            function pad(number) {
                return number < 10 ? '0' + number : String(number);
            }

            function escapeHtml(text) {
                return $('<div>').text(text == null ? '' : String(text)).html();
            }

            function compareDates(a, b) {
                if (a.year !== b.year) return a.year - b.year;
                if (a.month !== b.month) return a.month - b.month;
                return a.day - b.day;
            }

            function isLeap(year) {
                return (year % 4 === 0 && year % 100 !== 0) || year % 400 === 0;
            }

            function daysInMonth(year, month) {
                return new Date(Date.UTC(year, month, 0)).getUTCDate();
            }

            function addDuration(start, years, monthsToAdd, days) {
                var date = new Date(Date.UTC(start.year, start.month - 1, start.day));
                date.setUTCFullYear(date.getUTCFullYear() + years);
                date.setUTCMonth(date.getUTCMonth() + monthsToAdd);
                date.setUTCDate(date.getUTCDate() + days);
                return {
                    year: date.getUTCFullYear(),
                    month: date.getUTCMonth() + 1,
                    day: date.getUTCDate()
                };
            }

            function durationBetween(start, end) {
                var years = end.year - start.year;
                var monthCount = end.month - start.month;
                var days = end.day - start.day;
                if (days < 0) {
                    monthCount -= 1;
                    var previousMonth = end.month - 1;
                    var previousYear = end.year;
                    if (previousMonth < 1) {
                        previousMonth = 12;
                        previousYear -= 1;
                    }
                    days += daysInMonth(previousYear, previousMonth);
                }
                if (monthCount < 0) {
                    years -= 1;
                    monthCount += 12;
                }
                return { years: years, months: monthCount, days: days };
            }

            function unit(count, singular) {
                return count + ' ' + singular + (count === 1 ? '' : 's');
            }

            function formatDuration(duration) {
                var parts = [];
                if (duration.years) parts.push(unit(duration.years, 'year'));
                if (duration.months) parts.push(unit(duration.months, 'month'));
                if (duration.days || !parts.length) parts.push(unit(duration.days, 'day'));
                if (parts.length === 1) return parts[0];
                if (parts.length === 2) return parts[0] + ' and ' + parts[1];
                return parts[0] + ', ' + parts[1] + ', and ' + parts[2];
            }

            function formatAge(duration) {
                if (!duration.months && !duration.days) return unit(duration.years, 'year');
                return formatDuration(duration);
            }

            function completedYears(duration) {
                if (!duration.years) return 'under a year';
                return unit(duration.years, 'year');
            }

            function tense(date) {
                var comparison = compareDates(date, today);
                if (comparison < 0) return 'past';
                if (comparison > 0) return 'future';
                return 'present';
            }

            function dateLink(date) {
                var iso = date.year + '-' + pad(date.month) + '-' + pad(date.day);
                var label = months[date.month - 1] + ' ' + date.day + ', ' + date.year;
                var linkClass = compareDates(date, today) > 0
                    ? 'text-dotted-underline text-success'
                    : 'text-muted text-dotted-underline';
                return '<a href="/date/' + iso + '" class="' + linkClass + '">' + escapeHtml(label) + '</a>';
            }

            function renderParts(parts) {
                return parts.map(function(part) {
                    return part && part.html ? part.html : escapeHtml(part);
                }).join('');
            }

            function isStatementList(parts) {
                return parts && parts.length && Array.isArray(parts[0]);
            }

            function collectStatements(parts, items) {
                if (!parts || !parts.length) return;
                if (isStatementList(parts)) {
                    parts.forEach(function(item) { collectStatements(item, items); });
                    return;
                }
                items.push(parts);
            }

            function dateFromFractionalYear(value) {
                var year = Math.floor(value);
                var length = isLeap(year) ? 366 : 365;
                var dayOfYear = Math.round((value - year) * length) + 1;
                if (dayOfYear < 1) dayOfYear = 1;
                if (dayOfYear > length) dayOfYear = length;
                var date = new Date(Date.UTC(year, 0, dayOfYear));
                return {
                    year: date.getUTCFullYear(),
                    month: date.getUTCMonth() + 1,
                    day: date.getUTCDate()
                };
            }

            function dateAtAge(birth, age) {
                var wholeYears = Math.floor(age);
                var anniversary = addDuration(birth, wholeYears, 0, 0);
                var length = isLeap(anniversary.year) ? 366 : 365;
                var extraDays = Math.round((age - wholeYears) * length);
                return addDuration(anniversary, 0, 0, extraDays);
            }

            function sameDate(a, b) {
                return a && b && compareDates(a, b) === 0;
            }

            function near(a, b) {
                return Math.abs(a - b) < 0.05;
            }

            function ageInYears(birth, date) {
                var duration = durationBetween(birth, date);
                var length = isLeap(date.year) ? 366 : 365;
                return duration.years + (duration.months / 12) + (duration.days / length);
            }

            function possessive(name) {
                return name + "'s";
            }

            function spanLink(name, id, state) {
                if (!id) return name == null ? '' : String(name);
                var linkClass = window.lifespanSpanLinkClass
                    ? window.lifespanSpanLinkClass(state, 'text-dotted-underline')
                    : 'text-dotted-underline';
                return {
                    html: '<a href="/spans/' + encodeURIComponent(id) + '" class="' + linkClass + '">' + escapeHtml(name) + '</a>'
                };
            }

            function subjectRef() {
                return spanLink(subject.name, subject.id || data.spanId, subject.state);
            }

            function creatureSubject() {
                return !subject.type || subject.type === 'person' || subject.type === 'animal';
            }

            function verbSet() {
                var verbs = sentences.verbs || {};
                var subtype = subject.subtype;
                if (creatureSubject()) return verbs.creature || {};
                if (subject.type === 'band' || subject.type === 'organisation') return verbs.band || verbs.default || {};
                if (subject.type === 'place') return verbs.place || verbs.default || {};
                if (subject.type === 'event') return verbs.event || verbs.default || {};
                if (subject.type === 'thing' && (subtype === 'book' || subtype === 'novel')) return verbs.book || verbs.default || {};
                if (subject.type === 'thing' && (subtype === 'album' || subtype === 'track' || subtype === 'film')) return verbs.release || verbs.default || {};
                return verbs.default || {};
            }

            function beganWords() {
                var set = verbSet();
                return { phrase: set.began || 'began', title: set.began_title || 'start' };
            }

            function endedWords() {
                var set = verbSet();
                return { verb: set.ended || 'ended', title: set.ended_title || 'end' };
            }

            function ageTail(date) {
                var when = tense(date);
                var key = (creatureSubject() ? 'age_creature_' : 'age_span_') + when;
                return say(key, { years: completedYears(durationBetween(subject.birth, date)) });
            }

            function diedAtSentence(deathAge, clause) {
                if (creatureSubject()) {
                    return say(clause && clause.length ? 'subject_died_at_life' : 'subject_died_at', {
                        subject: subjectRef(),
                        age: formatAge(deathAge),
                        life: clause
                    });
                }
                return say(clause && clause.length ? 'subject_ended_after_life' : 'subject_ended_after', {
                    subject: subjectRef(),
                    years: completedYears(deathAge),
                    life: clause
                });
            }

            function diedBeforeAgeSentence(deathAge, reached) {
                if (creatureSubject()) {
                    return say('subject_died_before_age', {
                        subject: subjectRef(),
                        age: formatAge(deathAge),
                        reached: reached
                    });
                }
                return say('subject_ended_before_age', {
                    subject: subjectRef(),
                    years: completedYears(deathAge),
                    reached: reached
                });
            }

            function ageWhenViewerBorn(birthAge) {
                if (creatureSubject()) {
                    return say('subject_age_when_you_born', { subject: subjectRef(), age: formatAge(birthAge) });
                }
                return say('subject_existed_when_you_born', { subject: subjectRef(), years: completedYears(birthAge) });
            }

            function diedBefore(person, date) {
                return person.death && compareDates(date, person.death) > 0;
            }

            function sameDaySubject() {
                return subject.death && sameDate(subject.birth, subject.death);
            }

            function notYetBorn(person, date) {
                return compareDates(date, person.birth) < 0;
            }

            function subjectSentence(date) {
                if (notYetBorn(subject, date)) {
                    return say('subject_before_start', {
                        gap: formatDuration(durationBetween(date, subject.birth)),
                        subject: subjectRef(),
                        began: beganWords().phrase
                    });
                }
                if (diedBefore(subject, date)) {
                    var ended = sameDaySubject()
                        ? say('subject_after_same_day', {
                            gap: formatDuration(durationBetween(subject.death, date)),
                            subject: subjectRef()
                        })
                        : say('subject_after_end', {
                            gap: formatDuration(durationBetween(subject.death, date)),
                            subject: subjectRef(),
                            ended: endedWords().verb
                        });
                    if (!creatureSubject()) {
                        return ended;
                    }
                    return [
                        ended,
                        say('subject_would_have_been', { age: formatAge(durationBetween(subject.birth, date)) })
                    ];
                }
                if (sameDate(date, subject.birth)) {
                    return say('subject_started', { subject: subjectRef(), began: beganWords().phrase });
                }
                var life = subjectLifeSentence(date);
                if (life) return life;
                return say(creatureSubject() ? 'subject_age' : 'subject_existed', {
                    subject: subjectRef(),
                    age: ageTail(date)
                });
            }

            function viewerSentence(date) {
                if (notYetBorn(viewer, date)) {
                    return say('before_you_were_born', { gap: formatDuration(durationBetween(date, viewer.birth)) });
                }
                if (diedBefore(viewer, date)) {
                    return [
                        say('after_you_died', { gap: formatDuration(durationBetween(viewer.death, date)) }),
                        say('you_would_have_been', { age: formatAge(durationBetween(viewer.birth, date)) })
                    ];
                }
                if (sameDate(date, viewer.birth)) {
                    return say('you_were_born');
                }
                return say('you_age_' + tense(date), { years: completedYears(durationBetween(viewer.birth, date)) });
            }

            function viewerCurrentAge() {
                return durationBetween(viewer.birth, today);
            }

            function subjectCurrentAge() {
                if (subject.death) return null;
                return durationBetween(subject.birth, today);
            }

            function subjectAgeAtDeath() {
                if (!subject.death) return null;
                return durationBetween(subject.birth, subject.death);
            }

            function subjectAgeWhenViewerBorn() {
                if (compareDates(subject.birth, viewer.birth) >= 0) return null;
                return durationBetween(subject.birth, viewer.birth);
            }

            function marksDeath(date) {
                if (!subject.death) return false;
                if (sameDate(date, subject.death)) return true;
                if (subject.deathPrecision === 'year') {
                    return date.year === subject.death.year && date.month === 1 && date.day === 1;
                }
                if (subject.deathPrecision === 'month') {
                    return date.year === subject.death.year && date.month === subject.death.month && date.day === 1;
                }
                return false;
            }

            function youAtSubjectAge(phraseKey) {
                return sayText('title_you_at_their_age', {
                    possessive: possessive(subject.name),
                    phrase: sentences[phraseKey] || phraseKey
                });
            }

            function subjectAtYourAge() {
                return sayText('title_subject_at_your_age', { name: subject.name });
            }

            function positionHeadline(date) {
                if (sameDate(date, subject.birth)) return sayText('title_subject_began', { name: subject.name, began_title: beganWords().title });
                if (marksDeath(date)) return sayText('title_subject_ended', { name: subject.name, ended_title: endedWords().title });
                if (sameDate(date, viewer.birth)) return sayText('title_your_birth');
                if (sameDate(date, today)) return sayText('title_now');
                if (notYetBorn(subject, date)) return sayText('title_before_subject', { name: subject.name, began: beganWords().phrase });
                if (diedBefore(subject, date)) {
                    return sameDaySubject()
                        ? sayText('title_after_same_day', { name: subject.name })
                        : sayText('title_after_subject', { name: subject.name, ended: endedWords().verb });
                }
                if (notYetBorn(viewer, date)) return sayText('title_before_you');
                if (diedBefore(viewer, date)) return sayText('title_after_you');
                return sayText('title_at_this_date');
            }

            function absoluteStatements(value) {
                var date = dateFromFractionalYear(value);
                var viewerAgeNow = viewerCurrentAge();
                var whenSubjectWasViewerAge = addDuration(subject.birth, viewerAgeNow.years, viewerAgeNow.months, viewerAgeNow.days);
                var subjectNow = subjectCurrentAge();
                var whenViewerAtSubjectAge = subjectNow
                    ? addDuration(viewer.birth, subjectNow.years, subjectNow.months, subjectNow.days)
                    : null;
                var birthAge = subjectAgeWhenViewerBorn();
                var whenViewerAtBirthAge = birthAge
                    ? addDuration(viewer.birth, birthAge.years, birthAge.months, birthAge.days)
                    : null;
                var deathAge = subjectAgeAtDeath();
                var whenViewerAtDeathAge = deathAge
                    ? addDuration(viewer.birth, deathAge.years, deathAge.months, deathAge.days)
                    : null;

                var subjectLine = subjectSentence(date);
                var viewerLine = viewerLineFor(date, viewerSentence(date));
                var headline = positionHeadline(date);

                if (sameDate(date, whenSubjectWasViewerAge)) {
                    headline = subjectAtYourAge();
                    if (subject.death && compareDates(whenSubjectWasViewerAge, subject.death) > 0) {
                        subjectLine = diedBeforeAgeSentence(deathAge, 'your current age');
                    } else {
                        var when = tense(date);
                        subjectLine = datedSubjectLife(date) || say(when === 'future' ? 'subject_at_your_age_future' : 'subject_at_your_age_past', {
                            subject: subjectRef(),
                            date: { html: dateLink(date) }
                        });
                    }
                } else if (whenViewerAtSubjectAge && sameDate(date, whenViewerAtSubjectAge)) {
                    headline = youAtSubjectAge('phrase_current_age');
                    var matchWhen = tense(date);
                    subjectLine = say(matchWhen === 'future' ? 'you_at_their_current_age_future' : 'you_at_their_current_age_past', {
                        subject: subjectRef(),
                        date: { html: dateLink(date) }
                    });
                } else if (whenViewerAtDeathAge && sameDate(date, whenViewerAtDeathAge)) {
                    headline = youAtSubjectAge('phrase_age_at_death');
                    var deathWhen = tense(date);
                    var deathKey = creatureSubject() ? 'you_at_their_death_age_' : 'you_at_its_end_age_';
                    subjectLine = say(deathKey + (deathWhen === 'future' ? 'future' : 'past'), {
                        subject: subjectRef(),
                        date: { html: dateLink(date) }
                    });
                } else if (whenViewerAtBirthAge && sameDate(date, whenViewerAtBirthAge)) {
                    headline = youAtSubjectAge('phrase_age_when_you_born');
                    subjectLine = ageWhenViewerBorn(birthAge);
                }

                return {
                    headline: headline,
                    subject: subjectLine,
                    viewer: viewerLine,
                    compare: null
                };
            }

            function relativeStatements(value) {
                var viewerAgeNow = viewerCurrentAge();
                var viewerNowYears = today.year - viewer.birth.year;
                var subjectNow = subjectCurrentAge();
                var deathAge = subjectAgeAtDeath();
                var birthAge = subjectAgeWhenViewerBorn();
                var age = dateAtAge(subject.birth, value);
                var ageDuration = durationBetween(subject.birth, age);

                if (near(value, viewerNowYears)) {
                    var preciseDate = addDuration(subject.birth, viewerAgeNow.years, viewerAgeNow.months, viewerAgeNow.days);
                    var subjectLine;
                    if (subject.death && compareDates(preciseDate, subject.death) > 0) {
                        subjectLine = diedBeforeAgeSentence(deathAge, 'your current age');
                    } else {
                        subjectLine = relativeSubjectAtAge(preciseDate);
                    }
                    return {
                        headline: subjectAtYourAge(),
                        subject: subjectLine,
                        viewer: viewerLineFor(today, say('you_current_age', { years: completedYears(viewerAgeNow) })),
                        compare: null
                    };
                }

                if (subjectNow && near(value, ageInYears(subject.birth, today))) {
                    var yourDate = addDuration(viewer.birth, subjectNow.years, subjectNow.months, subjectNow.days);
                    return {
                        headline: youAtSubjectAge('phrase_current_age'),
                        subject: relativeSubjectAtAge(today),
                        viewer: relativeViewerAtAge(yourDate),
                        compare: null
                    };
                }

                if (deathAge && (near(value, deathAge.years) || near(value, ageInYears(subject.birth, subject.death)))) {
                    var atDeath = addDuration(viewer.birth, deathAge.years, deathAge.months, deathAge.days);
                    var deathClause = subjectActivityClause(subject.death);
                    return {
                        headline: youAtSubjectAge('phrase_age_at_death'),
                        subject: diedAtSentence(deathAge, deathClause),
                        viewer: relativeViewerAtAge(atDeath),
                        compare: null
                    };
                }

                if (birthAge && near(value, ageInYears(subject.birth, viewer.birth))) {
                    var atBirthAge = addDuration(viewer.birth, birthAge.years, birthAge.months, birthAge.days);
                    return {
                        headline: youAtSubjectAge('phrase_age_when_you_born'),
                        subject: ageWhenViewerBorn(birthAge),
                        viewer: relativeViewerAtAge(atBirthAge),
                        compare: null
                    };
                }

                var subjectDate = age;
                var viewerDate = dateAtAge(viewer.birth, value);
                var subjectLine;
                if (subject.death && compareDates(subjectDate, subject.death) > 0) {
                    subjectLine = diedBeforeAgeSentence(deathAge, 'this age');
                } else {
                    subjectLine = relativeSubjectAtAge(subjectDate);
                }
                var viewerLine;
                if (viewer.death && compareDates(viewerDate, viewer.death) > 0) {
                    viewerLine = say('you_died_before_this_age');
                } else {
                    viewerLine = relativeViewerAtAge(viewerDate);
                }
                var headline = sayText('title_you_and_subject', { name: subject.name });
                if (near(value, 0)) {
                    headline = sayText('title_subject_began', { name: subject.name, began_title: beganWords().title });
                } else if (subject.death && compareDates(subjectDate, subject.death) > 0) {
                    headline = sayText('title_you_past_death', { possessive: possessive(subject.name) });
                }
                return { headline: headline, subject: subjectLine, viewer: viewerLine, compare: null };
            }

            var activityCache = {};
            var viewerLifeTypes = ['residence', 'education', 'employment', 'has_role'];
            var subjectLifeTypes = viewerLifeTypes.concat(['membership', 'relationship']);

            function activitiesFor(spanId, types) {
                var key = spanId + ':' + types.join(',');
                if (Object.prototype.hasOwnProperty.call(activityCache, key)) return activityCache[key];
                var found = [];
                var seed = document.getElementById('timeline-seed-' + spanId);
                if (seed) {
                    try {
                        var parsed = JSON.parse(seed.textContent);
                        found = ((parsed.span && parsed.span.connections) || []).filter(function(connection) {
                            return types.indexOf(connection.type_id) !== -1 && connection.start_year;
                        });
                    } catch (error) {
                        found = [];
                    }
                }
                activityCache[key] = found;
                return found;
            }

            function viewerActivities() {
                return activitiesFor(viewer.id, viewerLifeTypes);
            }

            function subjectActivities() {
                return activitiesFor(data.spanId, subjectLifeTypes);
            }

            function expandedConnectionStart(connection) {
                return {
                    year: connection.start_year,
                    month: connection.start_month || 1,
                    day: connection.start_day || 1
                };
            }

            function expandedConnectionEnd(connection) {
                if (!connection.end_year) return null;
                var month = connection.end_month || 12;
                return {
                    year: connection.end_year,
                    month: month,
                    day: connection.end_day || daysInMonth(connection.end_year, month)
                };
            }

            function connectionCovers(connection, date) {
                if (compareDates(date, expandedConnectionStart(connection)) < 0) return false;
                var end = expandedConnectionEnd(connection);
                return !end || compareDates(date, end) <= 0;
            }

            function joinLinked(items) {
                if (!items.length) return [];
                if (items.length === 1) return items.slice();
                var parts = [items[0]];
                items.slice(1).forEach(function(item, index, rest) {
                    parts.push(index === rest.length - 1 ? (items.length === 2 ? ' and ' : ', and ') : ', ');
                    parts.push(item);
                });
                return parts;
            }

            function joinClauseParts(clauses) {
                if (!clauses.length) return null;
                var parts = [];
                clauses.forEach(function(clause, index) {
                    if (index > 0) parts.push(index === clauses.length - 1 ? (clauses.length === 2 ? ' and ' : ', and ') : ', ');
                    clause.forEach(function(part) { parts.push(part); });
                });
                return parts;
            }

            function activityClause(connections, date) {
                if (tense(date) === 'future') return null;
                var covered = connections.filter(function(connection) {
                    return connectionCovers(connection, date);
                });
                if (!covered.length) return null;
                var groups = {
                    residence: [],
                    education: [],
                    employment: [],
                    has_role: [],
                    membership: [],
                    relationship: []
                };
                covered.forEach(function(connection) {
                    var list = groups[connection.type_id];
                    if (!list) return;
                    var id = connection.target_id ? String(connection.target_id) : '';
                    var seen = list.some(function(item) {
                        return (id && item.id === id) || item.name === connection.target_name;
                    });
                    if (!seen) list.push({ name: connection.target_name, id: connection.target_id, state: connection.target_state });
                });
                function named(items) {
                    return joinLinked(items.map(function(item) {
                        return spanLink(item.name, item.id, item.state);
                    }));
                }
                var clauses = [];
                if (groups.residence.length) clauses.push([sentences.life_residence || 'living in '].concat(named(groups.residence)));
                if (groups.education.length) clauses.push([sentences.life_education || 'studying at '].concat(named(groups.education)));
                if (groups.employment.length) clauses.push([sentences.life_employment || 'working at '].concat(named(groups.employment)));
                if (groups.has_role.length) clauses.push([sentences.life_role || 'working as '].concat(named(groups.has_role)));
                if (groups.membership.length) clauses.push([sentences.life_membership || 'a member of '].concat(named(groups.membership)));
                if (groups.relationship.length) clauses.push([sentences.life_relationship || 'in a relationship with '].concat(named(groups.relationship)));
                return joinClauseParts(clauses);
            }

            function viewerActivityClause(date) {
                if (notYetBorn(viewer, date) || diedBefore(viewer, date)) return null;
                return activityClause(viewerActivities(), date);
            }

            function subjectActivityClause(date) {
                if (notYetBorn(subject, date) || diedBefore(subject, date)) return null;
                return activityClause(subjectActivities(), date);
            }

            function subjectLifeSentence(date) {
                var clause = subjectActivityClause(date);
                if (!clause) return null;
                return say('subject_life', { subject: subjectRef(), age: ageTail(date), life: clause });
            }

            function datedSubjectLife(date) {
                var life = subjectLifeSentence(date);
                if (life) {
                    return say('subject_life_on_date', { date: { html: dateLink(date) }, life: life });
                }
                if (tense(date) !== 'future') return null;
                return say('subject_age_on_date', {
                    date: { html: dateLink(date) },
                    subject: subjectRef(),
                    age: ageTail(date)
                });
            }

            function viewerLifeSentence(date) {
                var clause = viewerActivityClause(date);
                if (!clause) return null;
                return say('you_life_' + tense(date), {
                    years: completedYears(durationBetween(viewer.birth, date)),
                    life: clause
                });
            }

            function viewerLineFor(date, fallback) {
                return viewerLifeSentence(date) || fallback;
            }

            function viewerActivitySentence(date) {
                return viewerLineFor(date, viewerSentence(date));
            }

            function relativeSubjectAtAge(date) {
                if (notYetBorn(subject, date)) {
                    return say('subject_before_start', {
                        gap: formatDuration(durationBetween(date, subject.birth)),
                        subject: subjectRef(),
                        began: beganWords().phrase
                    });
                }
                if (diedBefore(subject, date)) {
                    return diedBeforeAgeSentence(subjectAgeAtDeath(), 'this age');
                }
                if (sameDate(date, subject.birth)) {
                    return say('subject_started', { subject: subjectRef(), began: beganWords().phrase });
                }
                var when = tense(date);
                var clause = subjectActivityClause(date);
                if (clause) {
                    return say('subject_life_when_' + when, {
                        subject: subjectRef(),
                        age: ageTail(date),
                        life: clause,
                        date: { html: dateLink(date) }
                    });
                }
                return say('subject_when_' + when, {
                    subject: subjectRef(),
                    age: ageTail(date),
                    date: { html: dateLink(date) }
                });
            }

            function relativeViewerAtAge(date) {
                if (notYetBorn(viewer, date)) {
                    return say('before_you_were_born', { gap: formatDuration(durationBetween(date, viewer.birth)) });
                }
                if (diedBefore(viewer, date)) {
                    return say('you_died_before_this_age');
                }
                if (sameDate(date, viewer.birth)) {
                    return say('you_were_born');
                }
                var when = tense(date);
                var years = completedYears(durationBetween(viewer.birth, date));
                var clause = viewerActivityClause(date);
                if (clause) {
                    return say('you_life_when_' + when, {
                        years: years,
                        life: clause,
                        date: { html: dateLink(date) }
                    });
                }
                return say('you_when_' + when, {
                    years: years,
                    date: { html: dateLink(date) }
                });
            }

            function creatorSpanFromSeed(spanId) {
                var seed = document.getElementById('timeline-seed-' + spanId);
                if (!seed) return null;
                try {
                    var parsed = JSON.parse(seed.textContent);
                    return parsed.span && parsed.span.span ? parsed.span.span : null;
                } catch (error) {
                    return null;
                }
            }

            function creatorIsCreature(milestone) {
                var type = milestone.creatorType;
                if (!type) {
                    var creatorId = milestone.sourceSpanId || subject.id || data.spanId;
                    if (String(creatorId) === String(subject.id || data.spanId)) return creatureSubject();
                    if (String(creatorId) === String(viewer.id)) return true;
                    var span = creatorSpanFromSeed(creatorId);
                    type = span && span.type_id;
                }
                return !type || type === 'person' || type === 'animal';
            }

            function creatorBirth(milestone) {
                if (milestone.creatorBirth && milestone.creatorBirth.year) {
                    return {
                        year: milestone.creatorBirth.year,
                        month: milestone.creatorBirth.month || 1,
                        day: milestone.creatorBirth.day || 1
                    };
                }
                if (!milestone.sourceSpanId || String(milestone.sourceSpanId) === String(data.spanId)) {
                    return subject.birth;
                }
                var seed = document.getElementById('timeline-seed-' + milestone.sourceSpanId);
                if (!seed) return null;
                try {
                    var span = JSON.parse(seed.textContent).span;
                    span = span && span.span;
                    if (!span || !span.start_year) return null;
                    return {
                        year: span.start_year,
                        month: span.start_month || 1,
                        day: span.start_day || 1
                    };
                } catch (error) {
                    return null;
                }
            }

            function sameAgeViewerSentence(birth, date) {
                if (!birth || compareDates(date, birth) < 0) return null;
                var age = durationBetween(birth, date);
                var yourDate = addDuration(viewer.birth, age.years, age.months, age.days);
                if (viewer.death && compareDates(yourDate, viewer.death) > 0) {
                    return say('you_died_before_that_age');
                }
                var when = tense(yourDate);
                var clause = viewerActivityClause(yourDate);
                return say((clause ? 'you_same_age_' : 'you_same_age_plain_') + when, {
                    years: completedYears(durationBetween(viewer.birth, yourDate)),
                    life: clause,
                    date: { html: dateLink(yourDate) }
                });
            }

            function workDateParts(milestone) {
                var stated = milestone.workDate;
                if (stated && stated.year) {
                    return {
                        year: stated.year,
                        month: stated.month || 1,
                        day: stated.day || 1,
                        stated: stated
                    };
                }
                var fromValue = dateFromFractionalYear(milestone.absolute);
                fromValue.stated = fromValue;
                return fromValue;
            }

            function statedDateLink(parts) {
                var stated = parts.stated || parts;
                var iso = parts.year + '-' + pad(parts.month) + '-' + pad(parts.day);
                var label = !stated.month
                    ? String(stated.year)
                    : (!stated.day
                        ? months[stated.month - 1] + ' ' + stated.year
                        : months[stated.month - 1] + ' ' + stated.day + ', ' + stated.year);
                var linkClass = compareDates(parts, today) > 0
                    ? 'text-dotted-underline text-success'
                    : 'text-muted text-dotted-underline';
                return '<a href="/date/' + iso + '" class="' + linkClass + '">' + escapeHtml(label) + '</a>';
            }

            function createdWorkParts(milestone) {
                var works = milestone.works || [];
                var workParts = [];
                works.forEach(function(work, index) {
                    if (index > 0) workParts.push(index === works.length - 1 ? ' and ' : ', ');
                    workParts.push(spanLink(work.name, work.id, work.state));
                });
                return workParts;
            }

            function createdWorkStatements(milestone) {
                var parts = workDateParts(milestone);
                var date = { year: parts.year, month: parts.month, day: parts.day };
                var works = milestone.works || [];
                var workParts = createdWorkParts(milestone);
                var when = tense(date);
                var stated = parts.stated || parts;
                var creatorName = milestone.sourceSpanId && String(milestone.sourceSpanId) === String(data.spanId)
                    ? subject.name
                    : (milestone.creatorName || subject.name);
                var creatorId = milestone.sourceSpanId || subject.id || data.spanId;
                var stem = milestone.kind === 'appeared' ? 'appeared' : 'created';
                var createdKey = (stated.month && stated.day ? stem + '_on' : stem + '_in') + (when === 'future' ? '_future' : '');
                var subjectLine = say(createdKey, {
                    date: { html: statedDateLink(parts) },
                    creator: spanLink(creatorName, creatorId, milestone.creatorState || subject.state),
                    works: workParts
                });
                var viewerLine = viewerActivitySentence(date);
                var sameAge = notYetBorn(viewer, date) ? sameAgeViewerSentence(creatorBirth(milestone), date) : null;
                return {
                    headline: milestone.caption || (works[0] && works[0].name) || sayText('title_created'),
                    subject: subjectLine,
                    viewer: sameAge ? [viewerLine, sameAge] : viewerLine,
                    compare: null
                };
            }

            function relativeCreatedWorkStatements(milestone, value) {
                var parts = workDateParts(milestone);
                var date = { year: parts.year, month: parts.month, day: parts.day };
                var works = milestone.works || [];
                var workParts = createdWorkParts(milestone);
                var birth = creatorBirth(milestone) || subject.birth;
                var creatorAge = durationBetween(birth, date);
                var subjectDate = addDuration(subject.birth, creatorAge.years, creatorAge.months, creatorAge.days);
                var viewerDate = addDuration(viewer.birth, creatorAge.years, creatorAge.months, creatorAge.days);
                var creatorName = milestone.sourceSpanId && String(milestone.sourceSpanId) === String(data.spanId)
                    ? subject.name
                    : (milestone.creatorName || subject.name);
                var creatorId = milestone.sourceSpanId || subject.id || data.spanId;
                if (String(creatorId) === String(viewer.id)) creatorName = 'you';
                var creatorRef = spanLink(creatorName, creatorId, milestone.creatorState || subject.state);
                var creatorCreature = creatorIsCreature(milestone);
                var years = completedYears(durationBetween(birth, date));
                var when = tense(date);
                var stem = milestone.kind === 'appeared' ? 'appeared' : 'created';
                var creatorClause = null;
                if (String(creatorId) === String(subject.id || data.spanId)) {
                    creatorClause = subjectActivityClause(date);
                } else if (String(creatorId) === String(viewer.id)) {
                    creatorClause = viewerActivityClause(date);
                }
                var createdKey = stem + (creatorCreature ? '_at_age' : '_after_years') + (creatorClause ? '_life' : '') + (when === 'future' ? '_future' : '');
                var createdLine = say(createdKey, {
                    years: years,
                    creator: creatorRef,
                    works: workParts,
                    life: creatorClause,
                    date: { html: statedDateLink(parts) }
                });
                var subjectLine = createdLine;
                if (String(creatorId) !== String(subject.id || data.spanId)) {
                    subjectLine = [createdLine, relativeSubjectAtAge(subjectDate)];
                } else if (subject.death && compareDates(subjectDate, subject.death) > 0) {
                    subjectLine = [createdLine, diedBeforeAgeSentence(subjectAgeAtDeath(), 'this age')];
                }
                var viewerLine = null;
                if (String(creatorId) !== String(viewer.id) || !creatorClause) {
                    viewerLine = relativeViewerAtAge(viewerDate);
                }
                return {
                    headline: milestone.caption || (works[0] && works[0].name) || sayText('title_created'),
                    subject: subjectLine,
                    viewer: viewerLine,
                    compare: null
                };
            }

            function renderMarker(detail) {
                if (!detail || String(detail.spanId) !== String(data.spanId) || !isFinite(detail.value)) return;
                sentences = sentencesForMode(detail.mode);
                var lines = detail.milestone && (detail.milestone.kind === 'created' || detail.milestone.kind === 'appeared')
                    ? (detail.mode === 'relative' ? relativeCreatedWorkStatements(detail.milestone, detail.value) : createdWorkStatements(detail.milestone))
                    : (detail.mode === 'relative' ? relativeStatements(detail.value) : absoluteStatements(detail.value));
                $card.find('.marker-reflection-title').text(lines.headline || sayText('title_at_this_date'));
                $card.find('.marker-reflection-prev').prop('disabled', !detail.hasPrevious);
                $card.find('.marker-reflection-now').prop('disabled', !!detail.atNow);
                $card.find('.marker-reflection-next').prop('disabled', !detail.hasNext);
                var items = [];
                collectStatements(lines.subject, items);
                collectStatements(lines.viewer, items);
                collectStatements(lines.compare, items);
                var $list = $card.find('.marker-reflection-lines');
                $list.empty();
                items.forEach(function(parts, index) {
                    $('<li>', { class: 'marker-reflection-line' + (index === items.length - 1 ? '' : ' mb-2') })
                        .html(renderParts(parts))
                        .appendTo($list);
                });
            }

            $card.on('click', '.marker-reflection-prev, .marker-reflection-now, .marker-reflection-next', function() {
                if ($(this).prop('disabled')) return;
                if ($(this).hasClass('marker-reflection-now')) {
                    $(document).trigger('lifespan:timeline-now', { spanId: String(data.spanId) });
                    return;
                }
                $(document).trigger('lifespan:timeline-skip', {
                    spanId: String(data.spanId),
                    direction: $(this).hasClass('marker-reflection-prev') ? -1 : 1
                });
            });

            $(document).on('lifespan:timeline-marker', function(event, detail) {
                renderMarker(detail);
            });
        });
        </script>
    @endpush
@endif

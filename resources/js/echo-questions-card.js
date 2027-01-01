$(function () {
    const $cards = $('.echo-questions-card');
    if (!$cards.length) {
        return;
    }

    function storageKey($card) {
        return 'lifespan.echoQuestions.skipped.' + ($card.data('user-id') || 'guest');
    }

    function readSkipped($card) {
        try {
            const raw = window.localStorage.getItem(storageKey($card));
            const parsed = raw ? JSON.parse(raw) : [];
            return Array.isArray(parsed) ? parsed : [];
        } catch (e) {
            return [];
        }
    }

    function writeSkipped($card, skipped) {
        window.localStorage.setItem(storageKey($card), JSON.stringify(skipped));
    }

    function applySkipped($card) {
        const skipped = readSkipped($card);
        let visibleCount = 0;

        $card.find('.echo-question-mini-card').each(function () {
            const $mini = $(this);
            const key = String($mini.data('question-key') || '');
            const isSkipped = skipped.indexOf(key) !== -1;
            $mini.toggleClass('d-none', isSkipped);
            if (!isSkipped) {
                visibleCount += 1;
            }
        });

        $card.find('.echo-questions-empty').toggleClass('d-none', visibleCount > 0);
        $card.find('.echo-questions-reset').toggleClass('d-none', skipped.length === 0);
    }

    $cards.each(function () {
        applySkipped($(this));
    });

    $(document).on('echo-questions:loaded', function () {
        $('.echo-questions-card').each(function () {
            applySkipped($(this));
        });
    });

    $(document).on('click', '.echo-question-skip', function (event) {
        event.preventDefault();
        event.stopPropagation();

        const $card = $(this).closest('.echo-questions-card');
        const key = String($(this).closest('.echo-question-mini-card').data('question-key') || '');
        if (!$card.length || !key) {
            return;
        }

        const skipped = readSkipped($card);
        if (skipped.indexOf(key) === -1) {
            skipped.push(key);
            writeSkipped($card, skipped);
        }

        $('.echo-questions-card').each(function () {
            applySkipped($(this));
        });
    });

    $(document).on('click', '.echo-questions-reset', function (event) {
        event.preventDefault();
        const $card = $(this).closest('.echo-questions-card');
        writeSkipped($card, []);
        $('.echo-questions-card').each(function () {
            applySkipped($(this));
        });
    });
});

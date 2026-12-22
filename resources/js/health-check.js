/**
 * The public health check's stepper (ADR-020).
 *
 * PROGRESSIVE ENHANCEMENT, NOT AN APPLICATION. The server renders one <form>
 * containing every step, all visible. This file hides all but one of them and
 * adds Back and Continue. Nothing here fetches, nothing here stores, and
 * nothing here submits: the form still posts exactly once, carrying every
 * answer, when the visitor presses Submit. Delete this file and the page is
 * the long form it was before - working, not broken - which is also what a
 * visitor with scripting switched off is served.
 *
 * WHY THE HIDDEN STEPS STILL SUBMIT. `hidden` is not `disabled`. A hidden
 * radio keeps its name and value and is serialised with the rest, so moving
 * between steps costs nothing and loses nothing - the answers live in the DOM,
 * which is the only place they need to live until the one POST at the end.
 *
 * WHAT IT MUST NEVER DO:
 *   - preselect a rating, or infer one. Nought is a real answer about a
 *     business and only the visitor may give it.
 *   - auto-advance when a rating is tapped. Somebody who taps 4 and means 3
 *     must still be looking at the question.
 *   - count a question as answered because its step was visited. The counter
 *     reads checked radios and nothing else.
 *   - show a score, a band, or any judgement. It has none and must acquire
 *     none.
 */

const FORM = '[data-hc-form]';

function initHealthCheck(form) {
    const steps = Array.from(form.querySelectorAll('[data-hc-step]'));
    if (steps.length < 2) {
        return;
    }

    const backButton = form.querySelector('[data-hc-back]');
    const nextButton = form.querySelector('[data-hc-next]');
    const submitButton = form.querySelector('[data-hc-submit]');
    const counter = form.querySelector('[data-hc-count]');
    // The hero lives outside the <form>, so it is looked up on the document.
    const heroDetail = Array.from(document.querySelectorAll('[data-hc-hero-detail]'));
    const heroTitle = document.querySelector('[data-hc-hero-title]');
    const totalQuestions = Number(form.dataset.hcTotalQuestions || 0);
    const lastStep = steps.length - 1;

    const indexOf = (step) => Number(step.dataset.hcStep);

    let current = clamp(Number(form.dataset.hcInitialStep || 0));

    /**
     * Show or hide an element by ATTRIBUTE, not by the `hidden` property.
     *
     * `el.hidden = true` only works on an HTMLElement: SVGElement does not
     * implement that IDL attribute, so the assignment silently creates a
     * expando property, sets no attribute, and the element stays on screen.
     * The decorative wheel is an <svg>, so this is not hypothetical.
     */
    function setHidden(element, isHidden) {
        if (isHidden) {
            element.setAttribute('hidden', '');
        } else {
            element.removeAttribute('hidden');
        }
    }

    function clamp(index) {
        return Math.max(0, Math.min(lastStep, Number.isNaN(index) ? 0 : index));
    }

    /* ---- Answers ---------------------------------------------------- */

    /** Every question on the page, as its group of six radios. */
    const questions = Array.from(form.querySelectorAll('[data-hc-question]'));

    const isAnswered = (question) => question.querySelector('input[data-hc-rating]:checked') !== null;

    const answeredCount = () => questions.reduce((n, q) => n + (isAnswered(q) ? 1 : 0), 0);

    /** The four fields a visitor must give us before anything else. */
    const requiredDetails = () =>
        Array.from(form.querySelectorAll('[data-hc-step="0"] input[name]')).filter((input) =>
            ['visitor_name', 'company_name', 'mobile', 'email'].includes(input.name),
        );

    /* ---- Rendering --------------------------------------------------- */

    function render({ focus = null } = {}) {
        steps.forEach((step) => {
            setHidden(step, indexOf(step) !== current);
        });

        const onLast = current === lastStep;
        const started = current > 0;

        // Fold the opening away once the visitor is answering questions, so
        // the first question of every department is near the top of the
        // screen rather than below a repeat of the introduction.
        heroDetail.forEach((part) => {
            setHidden(part, started);
        });

        if (heroTitle) {
            heroTitle.classList.toggle('text-xl', !started);
            heroTitle.classList.toggle('sm:text-2xl', !started);
            heroTitle.classList.toggle('text-sm', started);
            heroTitle.classList.toggle('text-ink-3', started);
            heroTitle.classList.toggle('text-ink', !started);
        }


        // Back appears from the second step onward. Continue and Submit are
        // mutually exclusive, so the visitor is never offered two ways
        // forward and never has to guess which one ends the form.
        toggle(backButton, current > 0);
        toggle(nextButton, !onLast);
        toggle(submitButton, onLast);

        updateCounter();

        if (focus) {
            focus.focus({ preventScroll: true });
            focus.scrollIntoView({ block: 'center', behavior: prefersReducedMotion() ? 'auto' : 'smooth' });
        } else {
            // A new step starts at its own top, not wherever the last one was
            // scrolled to.
            window.scrollTo({ top: 0, behavior: prefersReducedMotion() ? 'auto' : 'smooth' });
        }
    }

    function updateCounter() {
        if (!counter) {
            return;
        }

        const answered = answeredCount();

        // Truthful by construction: it is a count of checked radios, read
        // afresh each time. Visiting a step cannot raise it and skipping one
        // cannot either.
        counter.innerHTML = '';

        const strongPart = document.createElement('span');
        strongPart.className = 'font-medium text-ink-2';
        strongPart.textContent = `${answered} of ${totalQuestions}`;

        counter.append(strongPart, document.createTextNode(' answered'));
    }

    function toggle(button, visible) {
        if (button) {
            button.classList.toggle('hidden', !visible);
        }
    }

    function prefersReducedMotion() {
        return window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    }

    /* ---- Validating one step ----------------------------------------- */

    function clearMarks(step) {
        step.querySelectorAll('[data-hc-question]').forEach((question) => {
            question.classList.remove('hc-q--missing');
            question.removeAttribute('data-hc-invalid');
            const message = question.querySelector('[data-hc-error]');
            if (message && message.dataset.hcGenerated === 'true') {
                message.remove();
            }
        });
    }

    /**
     * Mark a question the visitor has not answered, and say so in words.
     *
     * The mark is a left bar AND a sentence: a colour on its own would leave
     * anyone who cannot see it with no idea which of five questions is at
     * fault.
     */
    function markMissing(question) {
        question.classList.add('hc-q--missing');
        question.setAttribute('data-hc-invalid', '');

        if (question.querySelector('[data-hc-error]')) {
            return;
        }

        const message = document.createElement('p');
        message.className = 'mt-2 text-sm font-medium text-danger';
        message.dataset.hcError = '';
        message.dataset.hcGenerated = 'true';
        message.textContent = 'Please choose a rating. 0 means "Not available", which is an answer.';
        question.append(message);
    }

    /**
     * The first thing wrong on a step, or null.
     *
     * Returns the control to move focus to, so the caller does not have to
     * know whether the step was the details or a department.
     */
    function firstProblem(index) {
        const step = steps.find((candidate) => indexOf(candidate) === index);
        if (!step) {
            return null;
        }

        clearMarks(step);

        if (index === 0) {
            const empty = requiredDetails().find((input) => input.value.trim() === '');
            if (empty) {
                // The optional block is folded away; an error inside it would
                // otherwise be focused while invisible. (It is only ever
                // required fields here, but the guard costs nothing.)
                const details = empty.closest('details');
                if (details) {
                    details.open = true;
                }
                return empty;
            }
            return null;
        }

        const unanswered = Array.from(step.querySelectorAll('[data-hc-question]')).filter(
            (question) => !isAnswered(question),
        );

        if (unanswered.length === 0) {
            return null;
        }

        unanswered.forEach(markMissing);

        // Focus the FIRST unanswered question's first rating, so the visitor
        // lands on the control they have to use rather than near it.
        return unanswered[0].querySelector('input[data-hc-rating]');
    }

    /* ---- Moving ------------------------------------------------------ */

    function goTo(index, options) {
        current = clamp(index);
        render(options);
    }

    if (nextButton) {
        nextButton.addEventListener('click', () => {
            const problem = firstProblem(current);

            if (problem) {
                // Stay put. The step is re-rendered so the marks and the
                // message are on screen, and focus moves to the question at
                // fault rather than the top of the page.
                render({ focus: problem });
                return;
            }

            goTo(current + 1);
        });
    }

    if (backButton) {
        // Back never validates. Someone going back to change an answer must
        // not be stopped by a different question they have not reached yet.
        backButton.addEventListener('click', () => goTo(current - 1));
    }

    /* ---- Answering --------------------------------------------------- */

    form.addEventListener('change', (event) => {
        const input = event.target;
        if (!input.matches('input[data-hc-rating]')) {
            return;
        }

        // NO AUTO-ADVANCE. The visitor stays on the question they just
        // answered, and can change their mind without losing their place.
        const question = input.closest('[data-hc-question]');
        if (question) {
            question.classList.remove('hc-q--missing');
            question.removeAttribute('data-hc-invalid');

            const generated = question.querySelector('[data-hc-error][data-hc-generated="true"]');
            if (generated) {
                generated.remove();
            }

            // Echo the meaning of the number in words, beside the question.
            const chosen = question.querySelector('[data-hc-chosen-for]');
            if (chosen) {
                const label = input.getAttribute('aria-label') || '';
                chosen.textContent = label;
                chosen.classList.toggle('hidden', label === '');
            }
        }

        updateCounter();
    });

    /* ---- Submitting -------------------------------------------------- */

    form.addEventListener('submit', (event) => {
        // Check every step, not just the last: the server requires all
        // thirty-five, and sending a submission we can already see will be
        // refused wastes the visitor a round trip on exhibition WiFi.
        for (let index = 0; index <= lastStep; index += 1) {
            const problem = firstProblem(index);

            if (problem) {
                event.preventDefault();
                goTo(index, { focus: problem });
                return;
            }
        }

        // THE EXISTING DOUBLE-SUBMISSION GUARD, kept exactly as it was: the
        // button is disabled on the way out so a double tap cannot post
        // twice. It is a convenience, not the protection - the real guard is
        // the UNIQUE index on submission_token, which also catches the POST a
        // browser retries by itself.
        if (submitButton) {
            submitButton.disabled = true;
            submitButton.textContent = 'Submitting…';
        }
    });

    /* ---- Boot -------------------------------------------------------- */

    // Marks rendered by the server for a refused submission, so the stepper
    // does not have to re-derive them before the visitor has touched
    // anything.
    const serverMarked = form.querySelector('[data-hc-invalid]');

    render();

    if (serverMarked) {
        const input = serverMarked.querySelector('input[data-hc-rating]');
        if (input) {
            input.focus({ preventScroll: true });
            serverMarked.scrollIntoView({ block: 'center' });
        }
    }
}

export function bootHealthCheck() {
    document.querySelectorAll(FORM).forEach(initHealthCheck);
}

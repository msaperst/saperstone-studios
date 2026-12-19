// Test-only observer: record event delivery, never typed keys or field values.
// Reinstalled after navigation by the BeforeStep hook.
(function () {
    if (!window.__behatInputTrace) {
        const trace = {events: [], step: null};
        window.__behatInputTrace = trace;
        function describe(element) {
            return element && element.tagName ? {
                tag: element.tagName.toLowerCase(),
                id: element.id || null
            } : null;
        }
        for (const type of ['pointerover', 'pointerout', 'pointerdown', 'pointerup', 'click', 'keydown', 'keyup',
            'input', 'change', 'focusin', 'focusout']) {
            document.addEventListener(type, function (event) {
                trace.events.push({
                    type: event.type,
                    trusted: event.isTrusted,
                    target: describe(event.target),
                    active: describe(document.activeElement),
                    step: trace.step,
                    time: Math.round(performance.now())
                });
                if (trace.events.length > 100) {
                    trace.events.shift();
                }
            }, true);
        }
    }
    window.__behatInputTrace.step = arguments[0];
}).call(null, arguments[0]);

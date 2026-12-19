const assert = require('node:assert/strict');
const {test} = require('node:test');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const source = fs.readFileSync(path.join(__dirname, '../ui/diagnostics/input-trace.js'), 'utf8');

function fixture() {
    const listeners = new Map();
    const input = {tagName: 'INPUT', id: 'password', value: 'private test value'};
    const context = vm.createContext({
        window: {},
        document: {
            activeElement: input,
            addEventListener(type, handler, capture) {
                assert.equal(capture, true);
                assert.equal(listeners.has(type), false);
                listeners.set(type, handler);
            }
        },
        performance: {now: () => 42},
        arguments: [10]
    });
    return {context, listeners, input};
}

test('captures trusted input metadata without recording keystrokes or values', () => {
    const {context, listeners, input} = fixture();
    vm.runInContext(source, context);
    listeners.get('keydown')({
        type: 'keydown', target: input, isTrusted: true, key: 'secret'
    });
    const events = JSON.parse(JSON.stringify(context.window.__behatInputTrace.events));
    assert.deepEqual(events, [{
        type: 'keydown', trusted: true, target: {tag: 'input', id: 'password'},
        active: {tag: 'input', id: 'password'}, step: 10, time: 42
    }]);
    assert.equal(JSON.stringify(events).includes('secret'), false);
    assert.equal(JSON.stringify(events).includes('private test value'), false);
});

test('reinstallation updates step without duplicate listeners and bounds the trace', () => {
    const {context, listeners, input} = fixture();
    vm.runInContext(source, context);
    listeners.get('click')({type: 'click', target: input, isTrusted: true});
    context.arguments = [11];
    vm.runInContext(source, context);
    assert.equal(context.window.__behatInputTrace.events[0].step, 10);
    for (let i = 0; i < 105; i++) {
        listeners.get('input')({type: 'input', target: input, isTrusted: false});
    }
    const events = context.window.__behatInputTrace.events;
    assert.equal(events.length, 100);
    assert.equal(events[0].step, 11);
    assert.equal(events[99].trusted, false);
    assert.equal(listeners.size, 11);
});

test('captures native pointer transitions even when no click occurs', () => {
    const {context, listeners, input} = fixture();
    vm.runInContext(source, context);
    listeners.get('pointerover')({type: 'pointerover', target: input, isTrusted: true});
    listeners.get('pointerout')({type: 'pointerout', target: input, isTrusted: true});
    const events = JSON.parse(JSON.stringify(context.window.__behatInputTrace.events));
    assert.deepEqual(events.map(event => event.type), ['pointerover', 'pointerout']);
    assert.equal(events[0].target.id, 'password');
});

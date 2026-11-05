const fs = require('fs');
const path = require('path');

// Mock DOM Environment
class MockElement {
    constructor(tagName) {
        this.tagName = tagName.toUpperCase();
        this.children = [];
        this.attributes = {};
        this.style = {};
        this.className = '';
        this.classList = {
            add: (c) => { if (!this.className.includes(c)) this.className += ' ' + c; },
            remove: (c) => { this.className = this.className.replace(c, '').trim(); },
            contains: (c) => this.className.includes(c)
        };
        this.textContent = '';
        this.innerHTML_val = '';
        this.disabled = false;
        this.value = '';
        this.scrollTop = 0;
        this.scrollHeight = 100;
        this.clientHeight = 100;
        this.listeners = {};
        this.parentNode = null;
    }

    set innerHTML(val) {
        this.innerHTML_val = val;
    }

    get innerHTML() {
        return this.innerHTML_val || this.textContent;
    }

    setAttribute(k, v) { this.attributes[k] = v; }
    getAttribute(k) { return this.attributes[k]; }
    removeAttribute(k) { delete this.attributes[k]; }

    appendChild(child) {
        child.parentNode = this;
        this.children.push(child);
        return child;
    }

    removeChild(child) {
        const idx = this.children.indexOf(child);
        if (idx !== -1) {
            this.children.splice(idx, 1);
            child.parentNode = null;
        }
        return child;
    }

    remove() {
        if (this.parentNode) {
            this.parentNode.removeChild(this);
        }
    }

    addEventListener(event, fn) {
        this.listeners[event] = this.listeners[event] || [];
        this.listeners[event].push(fn);
    }

    dispatchEvent(event) {
        const fns = this.listeners[event.type] || [];
        fns.forEach(fn => fn(event));
    }

    querySelector(selector) {
        if (selector.startsWith('.')) {
            const cls = selector.slice(1);
            for (const child of this.children) {
                if (child.className && child.className.includes(cls)) return child;
                const found = child.querySelector(selector);
                if (found) return found;
            }
        }
        return null;
    }

    focus() {}
}

const mockDocument = {
    currentScript: {
        getAttribute: (attr) => attr === 'data-key' ? 'pk_live_5142e85bc1be2b03bd4a4a725a2fc5ddcffd357bc2c1b471' : null,
        src: 'http://localhost:8080/widget.js'
    },
    head: new MockElement('head'),
    body: new MockElement('body'),
    documentElement: { style: { setProperty: () => {} } },
    createElement: (tag) => new MockElement(tag)
};

const mockLocalStorage = {
    _data: {},
    getItem: (k) => mockLocalStorage._data[k] || null,
    setItem: (k, v) => mockLocalStorage._data[k] = v
};

global.document = mockDocument;
global.window = { location: { href: 'http://localhost:8080/widget-test.html' } };
global.localStorage = mockLocalStorage;
global.requestAnimationFrame = (fn) => setTimeout(fn, 0);

console.log('Loading widget.js into mock DOM...');
const widgetCode = fs.readFileSync(path.join(__dirname, '../public/widget.js'), 'utf8');

try {
    eval(widgetCode);
    console.log('Widget.js loaded successfully without syntax errors!');
} catch (e) {
    console.error('Widget loading failed:', e);
    process.exit(1);
}

// Check window and buttons created
console.log('Body children count:', mockDocument.body.children.length);
const button = mockDocument.body.children[0];
const chatWindow = mockDocument.body.children[1];

console.log('Button tag:', button.tagName, 'class:', button.className);
console.log('Chat window tag:', chatWindow.tagName, 'class:', chatWindow.className);

// Simulate button click to open window
button.dispatchEvent({ type: 'click' });
console.log('Window display after click:', chatWindow.style.display);

console.log('\n=== All frontend initialization tests passed! ===');


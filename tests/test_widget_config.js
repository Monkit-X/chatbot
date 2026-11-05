const http = require('http');

const keys = [
    'pk_live_5142e85bc1be2b03bd4a4a725a2fc5ddcffd357bc2c1b471',
    'pk_live_084245d5532f9cb7cbe046cceb9d510c3606ed432d4954d5'
];

keys.forEach(key => {
    http.get(`http://localhost:8080/api/widget/config.php?key=${key}`, res => {
        let raw = '';
        res.on('data', c => raw += c);
        res.on('end', () => {
            console.log(`Key ${key.slice(0, 15)}... config:`);
            console.log(raw);
        });
    });
});


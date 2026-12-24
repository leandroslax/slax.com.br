'use strict';
const assert = require('node:assert/strict');
const source = require('node:fs').readFileSync(__dirname + '/../ops/zabbix-media.js', 'utf8');
const script = new Function('value', 'HttpRequest', source);
for (const phase of ['PROBLEM','RECOVERY']) {
    const input = {phase, event_id: phase === 'PROBLEM' ? '10' : '11', problem_id:'10',
        scenario:'database_down',severity:'5',owner:'ignored'};
    for (const status of [200,201,202,401,409,429,503]) {
        const headers = [];
        let sent;
        class Mock {
            addHeader(h) { headers.push(h); }
            post(url, body) { assert.equal(url,'https://portal.example.invalid/portal/zabbix.php'); sent=JSON.parse(body); }
            getStatus() { return status; }
        }
        const run = () => script(JSON.stringify(input),Mock);
        if (status < 300) assert.equal(run(),'OK');
        else assert.throws(run, new RegExp('Webhook HTTP '+status));
        assert.deepEqual(sent,{phase,event_id:input.event_id,problem_id:'10',scenario:'database_down',severity:5});
        assert.ok(headers.some(h=>h.startsWith('Authorization: Basic ')));
        assert.ok(headers.some(h=>h.startsWith('X-Slax-Authorization: Bearer ')));
    }
}
console.log('PASS media placeholders, fields and response codes');

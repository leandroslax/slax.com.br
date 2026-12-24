// Illustrative Media Type script body. All credentials and the destination are placeholders.
var p = JSON.parse(value);
var request = new HttpRequest();
request.addHeader('Content-Type: application/json');
request.addHeader('Authorization: Basic <PRIVATE_BASIC_BASE64>');
request.addHeader('X-Slax-Authorization: Bearer <PRIVATE_INSTANCE_TOKEN>');
request.post('https://portal.example.invalid/portal/zabbix.php', JSON.stringify({
    phase: p.phase,
    event_id: p.event_id,
    problem_id: p.problem_id,
    scenario: p.scenario,
    severity: Number(p.severity)
}));
var status = request.getStatus();
if (status !== 200 && status !== 201 && status !== 202) {
    throw 'Webhook HTTP ' + status;
}
return 'OK';

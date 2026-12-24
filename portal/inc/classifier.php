<?php
declare(strict_types=1);

// Only these codes can cross the application boundary.
const MOCK_SIGNALS = [
    'dba'=>'banco|sql|database|mysql',
    'cloud'=>'cloud|disco|instância',
    'data_pipeline'=>'pipeline|etl',
    'security'=>'acesso|segurança',
    'analytics'=>'dashboard|analytics',
    'governance'=>'governança',
    'ai'=>'generativa',
];

function classification_input(string $subject): array
{
    if (strlen($subject)>760 || !preg_match('//u',$subject)) throw new DomainException();
    $matches=[];
    foreach (MOCK_SIGNALS as $code=>$pattern) {
        if (preg_match('/\b(?:'.$pattern.')\b/iu',$subject)) $matches[]=$code;
    }
    if (count($matches)!==1) throw new DomainException();
    return ['topic'=>$matches[0],
        'impact'=>preg_match('/\b(?:indisponível|crítico|parado)\b/iu',$subject)?'outage':'unspecified'];
}

function classification_expected(array $input): array
{
    if (array_keys($input)!==['topic','impact'] ||
        !in_array($input['topic'],array_keys(MOCK_SIGNALS),true) ||
        !in_array($input['impact'],['outage','unspecified'],true)) throw new DomainException();
    return ['category'=>$input['topic'],'priority'=>$input['impact']==='outage'?'high':'normal',
        'basis'=>'keyword','confidence'=>null];
}

interface ClassificationProvider
{
    public function classify(array $input): string;
}

final class MockClassification implements ClassificationProvider
{
    public function classify(array $input): string
    {
        return json_encode(classification_expected($input),JSON_THROW_ON_ERROR);
    }
}

function classification_validate(string $final,array $input): array
{
    if (strlen($final)>256) throw new DomainException();
    $value=json_decode($final,true,3,JSON_THROW_ON_ERROR);
    // Canonical encoding also excludes duplicate keys, hidden escapes and trailing bytes.
    if ($value!==classification_expected($input) || json_encode($value)!==$final) throw new DomainException();
    return $value;
}

final class MockTransport
{
    public function capture(string $url,string $body,int $timeout): array
    {
        return [$url,$body,$timeout];
    }
}

final class NvidiaClassification implements ClassificationProvider
{
    const MODEL='nvidia/nemotron-3-ultra-550b-a55b';

    public function classify(array $input): string
    {
        throw new LogicException('disabled');
    }

    public function preview(MockTransport $mock,array $input,string $model=self::MODEL): array
    {
        classification_expected($input);
        if ($model!==self::MODEL) throw new DomainException();
        $body=json_encode(['model'=>$model,'max_tokens'=>128,'messages'=>[
            ['role'=>'system','content'=>'Classify codes only. Return final JSON with category, priority, basis and null confidence.'],
            ['role'=>'user','content'=>json_encode($input,JSON_THROW_ON_ERROR)]
        ]],JSON_THROW_ON_ERROR);
        if (strlen($body)>512) throw new DomainException();
        return $mock->capture('https://integrate.api.nvidia.com/v1/chat/completions',$body,3);
    }
}

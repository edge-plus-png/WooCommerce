<?php
// Real WooCommerce handler; synthetic gateway responses; local fixture only.
require __DIR__ . '/payment-lifecycle.php';

$fields = [
  'edge_nmi_cardholder_auth' => 'cardholder_auth',
  'edge_nmi_cavv' => 'cavv',
  'edge_nmi_eci' => 'eci',
  'edge_nmi_3ds_version' => 'three_ds_version',
  'edge_nmi_ds_id' => 'directory_server_id',
];
$cases = [];
foreach ($fields as $posted => $sent) {
  $cases[] = ['label'=>'absent '.$sent, 'post'=>[$posted=>''], 'response'=>$approved, 'result'=>'success'];
}
$empty = array_fill_keys(array_keys($fields), '');
$cases[] = ['label'=>'all five absent', 'post'=>$empty, 'response'=>$approved, 'result'=>'success'];
foreach ($fields as $posted => $sent) {
  $cases[] = ['label'=>'opaque '.$sent, 'post'=>[$posted=>'provider:opaque/value+outside-old-format'], 'response'=>$approved, 'result'=>'success'];
}
$cases[] = ['label'=>'all five opaque', 'post'=>array_fill_keys(array_keys($fields), 'provider:opaque/value+outside-old-format'), 'response'=>$approved, 'result'=>'success'];
$cases[] = ['label'=>'gateway decline with all five absent', 'post'=>$empty, 'response'=>'response=2&response_code=200&responsetext=Fixture+gateway+decline', 'result'=>'failure'];

foreach ($cases as $case) {
  $order = edge_qa_order();
  $before = count($GLOBALS['edge_qa_requests']);
  $result = edge_qa_submit($order, $case['response'], 'sale', $case['post']);
  $request = end($GLOBALS['edge_qa_requests']);
  edge_qa_assert(count($GLOBALS['edge_qa_requests']) === $before + 1, $case['label'].': payment is submitted exactly once to the intercepted gateway');
  edge_qa_assert($result['result'] === $case['result'], $case['label'].': gateway response determines payment result');
  foreach ($case['post'] as $posted => $value) {
    $sent = $fields[$posted];
    edge_qa_assert($value === '' ? !array_key_exists($sent, $request) : (($request[$sent] ?? '') === $value), $case['label'].': '.$sent.' is omitted when absent or forwarded when supplied');
  }
}
edge_qa_assert(count($GLOBALS['edge_qa_responses']) === 0, 'five-field scenarios consumed every expected gateway response');
echo "Five-field forwarding fixture complete.\n";

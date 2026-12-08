import test from 'node:test';
import assert from 'node:assert/strict';
import { PHP, loadPHPRuntime } from '@php-wasm/universal';
import { getPHPLoaderModule } from '@php-wasm/node-8-3';

test('bundled PHP can execute existing typed PDO handlers with asynchronous SQL messages', async () => {
  const php = new PHP(await loadPHPRuntime(await getPHPLoaderModule()));
  try {
    php.onMessage(async () => JSON.stringify({ answer: 42 }));
    const result = await php.run({code: '<?php echo json_encode([class_exists("PDO"),json_decode(post_message_to_js("check"),true)]);'});
    assert.equal(result.errors, '');
    assert.deepEqual(JSON.parse(result.text), [true, {answer: 42}]);
  } finally { php.exit(); }
});

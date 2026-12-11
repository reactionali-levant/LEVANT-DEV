<?php

declare(strict_types=1);

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `hermes/skills/levant-operator/scripts/levant-api.sh`, run against a
 * stand-in `curl` that records its arguments and its stdin — no network, no
 * real profile: HOME and LEVANT_ENV_FILE point into a private temporary
 * directory, and the token is synthetic.
 *
 * Pinned (review 2026-11-19): the bearer token never appears in curl's argv
 * (where any user on the VPS reads it from the process list) and travels on
 * stdin instead; an id, a revision or a filter that is not a plain number or
 * word is refused before any request is built, so it cannot steer the token
 * to another path or add a parameter.
 */
final class HermesLevantApiScriptTest extends TestCase
{
    private const TOKEN = 'synthetic-token-not-real-7f3a91';

    private string $root;

    /** The interpreter this case runs the script under (see `shells()`). */
    private string $bash = '/bin/bash';

    /**
     * Every bash on this machine: macOS ships 3.2 at /bin/bash, the VPS runs
     * 5.x, and string handling differs between them, so each case runs under
     * each one found.
     *
     * @return array<string,array{0:string}>
     */
    public static function shells(): array
    {
        $found = [];
        foreach (['/bin/bash', '/usr/bin/bash', '/usr/local/bin/bash', '/opt/homebrew/bin/bash'] as $path) {
            $real = is_executable($path) ? (realpath($path) ?: $path) : null;
            if ($real !== null && ! in_array($real, array_column($found, 0), true)) {
                $found[$path] = [$real];
            }
        }

        return $found === [] ? ['no bash' => ['']] : $found;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'hermes-api-'.bin2hex(random_bytes(6));
        mkdir($this->root.'/bin', 0o700, true);
        mkdir($this->root.'/home', 0o700);
        file_put_contents($this->root.'/profile.env', 'LEVANT_AGENT_TOKEN="'.self::TOKEN."\"\nLEVANT_BASE_URL=https://levant.invalid\n");
        // Records what it was given; answers like the API would.
        file_put_contents($this->root.'/bin/curl', "#!/bin/bash\nprintf '%s\\n' \"\$@\" > \"\$FAKE_CURL_DIR/args\"\ncat > \"\$FAKE_CURL_DIR/stdin\"\nprintf '{\"ok\":true}\\n'\n");
        chmod($this->root.'/bin/curl', 0o700);
    }

    protected function tearDown(): void
    {
        foreach (['bin/curl', 'args', 'stdin', 'profile.env'] as $file) {
            @unlink($this->root.'/'.$file);
        }
        @rmdir($this->root.'/bin');
        @rmdir($this->root.'/home');
        @rmdir($this->root);
        parent::tearDown();
    }

    #[DataProvider('shells')]
    public function test_the_token_reaches_curl_on_stdin_and_never_in_its_arguments(string $bash): void
    {
        $this->under($bash);
        [$exit] = $this->script('claim', '1420');

        $this->assertSame(0, $exit);
        $args = (string) file_get_contents($this->root.'/args');
        $this->assertStringNotContainsString(self::TOKEN, $args, 'the token is visible in the process list');
        $this->assertStringContainsString("-H\n@-\n", $args);
        $this->assertStringContainsString('https://levant.invalid/api/starlink/intake/requests/1420/claim', $args);
        $this->assertSame('Authorization: Bearer '.self::TOKEN."\n", file_get_contents($this->root.'/stdin'));
    }

    #[DataProvider('shells')]
    public function test_an_id_or_revision_that_is_not_a_number_is_refused_before_any_request(string $bash): void
    {
        $this->under($bash);
        foreach ([
            ['request', '1/../../platform/me?'],
            ['claim', '12?x=1'],
            ['escalate', '12', '1; rm'],
            ['withdraw', '12', '../3', '1'],
            ['complete', '12', 'done', '007'],
            ['complete', '12', 'maybe', '1'],
            ['requests', '--status', 'pending&type=plan_change'],
            ['requests', '--page'],
        ] as $call) {
            [$exit] = $this->script(...$call);
            $this->assertSame(2, $exit, implode(' ', $call).' was not refused');
            $this->assertFileDoesNotExist($this->root.'/args', implode(' ', $call).' reached curl');
        }
    }

    #[DataProvider('shells')]
    public function test_plain_filters_and_free_text_still_build_the_request(string $bash): void
    {
        $this->under($bash);
        [$exit] = $this->script('requests', '--status', 'pending', '--page', '2');
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('https://levant.invalid/api/starlink/intake/requests?status=pending&page=2', (string) file_get_contents($this->root.'/args'));

        [$exit] = $this->script('convert', '12', 'device_stop', "line one\n\"quoted\"\ttab", '3');
        $this->assertSame(0, $exit);
        $args = explode("\n", (string) file_get_contents($this->root.'/args'));
        $body = $args[array_search('--data', $args, true) + 1] ?? null;
        $this->assertSame(
            ['target' => 'device_stop', 'reason' => "line one\n\"quoted\"\ttab", 'revision' => 3],
            json_decode((string) $body, true, 8, JSON_THROW_ON_ERROR),
        );
    }

    /*
     * Every body the script builds, decoded as JSON — the one test that can
     * tell `"reason":007` (not JSON) from `"reason":"007"`. Ids and revisions
     * are numbers, every text field a string whatever it looks like (`007`,
     * `123`, `-5`, `1e3`), and free text keeps every character, control
     * characters included. Both the real request (`--data`) and the dry run's
     * printed body (no token; what the owner reads before provisioning).
     * Found by independent verification: a reason of `007` was emitted bare.
     */
    #[DataProvider('shells')]
    public function test_every_body_decodes_as_json_with_numbers_numeric_and_text_textual(string $bash): void
    {
        $this->under($bash);
        $reasons = ['007', '123', '-5', '1e3', '0', "back\\slash \"q\" \u{0627}\u{0644}\u{0633}\u{0628}\u{0628}", "ctl \x01\x08\x0c\x1b\x1f\x7f end", "nl\ncr\rtab\t", 'A literal'];
        $calls = [
            [['escalate', '12', '3'], ['reason' => 'payment_due', 'revision' => 3]],
            [['withdraw', '12', '45', '0'], ['handoff_id' => 45, 'revision' => 0]],
            [['complete', '12', 'not_done', '7'], ['outcome' => 'not_done', 'revision' => 7]],
            ...array_map(static fn (string $reason): array => [['convert', '12', 'device_stop', $reason, '3'], ['target' => 'device_stop', 'reason' => $reason, 'revision' => 3]], $reasons),
        ];

        foreach ($calls as [$call, $expected]) {
            $label = json_encode($call, JSON_INVALID_UTF8_SUBSTITUTE);
            [$exit] = $this->script(...$call);
            $this->assertSame(0, $exit, "{$label} was refused");
            $args = explode("\n", (string) file_get_contents($this->root.'/args'));
            // The body is the argument after --data; a newline in it is escaped, so it is one line.
            $body = $args[array_search('--data', $args, true) + 1] ?? null;
            $this->assertSame($expected, json_decode((string) $body, true, 8, JSON_THROW_ON_ERROR), "{$label}: live body");

            [$exit, , $stdout] = $this->script(...[...$call, '--dry-run']);
            $this->assertSame(0, $exit, "{$label} dry run was refused");
            $this->assertMatchesRegularExpression('/^# body: (.*)$/m', $stdout, "{$label}: no dry-run body");
            preg_match('/^# body: (.*)$/m', $stdout, $printed);
            $this->assertSame($expected, json_decode($printed[1], true, 8, JSON_THROW_ON_ERROR), "{$label}: dry-run body");
        }
    }

    /** Text that is not UTF-8 cannot be a JSON string: refused before any request, never sent mangled. */
    #[DataProvider('shells')]
    public function test_text_that_is_not_utf8_is_refused_before_any_request(string $bash): void
    {
        $this->under($bash);
        // A stray byte, a truncated sequence, an overlong `/`, a UTF-16 surrogate.
        foreach (["bad \xff\xfe byte", "cut \xd8", "over \xc0\xaf long", "sur \xed\xa0\x80 rogate"] as $reason) {
            foreach ([[], ['--dry-run']] as $mode) {
                [$exit, $stderr, $stdout] = $this->script('convert', '12', 'device_stop', $reason, '3', ...$mode);
                $label = bin2hex($reason).' '.implode(' ', $mode);
                $this->assertSame(2, $exit, "{$label} was not refused");
                $this->assertStringContainsString('UTF-8', $stderr, $label);
                $this->assertStringNotContainsString('# POST', $stdout, "{$label}: a request was still shown");
                $this->assertFileDoesNotExist($this->root.'/args', "{$label}: a request was still sent");
            }
        }
        // The control: multi-byte text that IS UTF-8 (Arabic, 2-byte; an emoji, 4-byte) is sent whole.
        [$exit] = $this->script('convert', '12', 'device_stop', 'سبب 🚀', '3');
        $this->assertSame(0, $exit);
    }

    private function under(string $bash): void
    {
        if ($bash === '') {
            $this->markTestSkipped('no bash on this machine');
        }
        $this->bash = $bash;
    }

    /** @return array{0:int,1:string,2:string} exit code, stderr and stdout */
    private function script(string ...$args): array
    {
        @unlink($this->root.'/args');
        @unlink($this->root.'/stdin');
        $script = dirname(__DIR__, 2).'/hermes/skills/levant-operator/scripts/levant-api.sh';
        $process = proc_open(
            [$this->bash, $script, ...$args],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->root,
            [
                'PATH' => $this->root.'/bin:/usr/bin:/bin',
                'HOME' => $this->root.'/home',
                'LEVANT_ENV_FILE' => $this->root.'/profile.env',
                'FAKE_CURL_DIR' => $this->root,
            ],
        );
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $stderr, $stdout];
    }
}

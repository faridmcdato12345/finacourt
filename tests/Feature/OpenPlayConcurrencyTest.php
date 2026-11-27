<?php

namespace Tests\Feature;

use App\Enums\OpenPlaySkillLevel;
use App\Enums\OpenPlayStatus;
use App\Enums\OpenPlayVisibility;
use App\Enums\PaymentMode;
use App\Models\CourtResource;
use App\Models\Membership;
use App\Models\OpenPlay;
use App\Models\OpenPlayParticipant;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\Sport;
use App\Models\User;
use App\Models\Venue;
use App\OpenPlays\JoinOpenPlay;
use App\Payments\Contracts\PaymentProvider;
use App\Payments\HostedCheckout;
use App\Payments\PaymentProviderRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class OpenPlayConcurrencyTest extends TestCase
{
    use DatabaseMigrations;

    public function test_simultaneous_last_spot_attempts_cannot_oversell(): void
    {
        $provider = new OpenPlayConcurrencyProvider;
        app(PaymentProviderRegistry::class)->register($provider);
        config()->set('payments.online_provider', $provider->key());

        $organization = Organization::factory()->create(['timezone' => 'Asia/Manila']);
        $owner = User::factory()->create();
        Membership::factory()->owner()->for($owner)->for($organization)->create();
        $venue = Venue::factory()->for($organization)->published()->verified()->create();
        $sport = Sport::factory()->create(['is_active' => true]);
        $resource = CourtResource::factory()->for($venue)->for($sport)->create(['is_active' => true]);
        $players = User::factory()->count(2)->create();
        $start = CarbonImmutable::now('UTC')->addDays(7)->startOfHour();
        $session = OpenPlay::query()->create([
            'organization_id' => $organization->getKey(),
            'venue_id' => $venue->getKey(),
            'resource_id' => $resource->getKey(),
            'sport_id' => $sport->getKey(),
            'created_by_user_id' => $owner->getKey(),
            'reference' => 'OP-'.Str::ulid(),
            'title' => 'One remaining spot',
            'starts_at' => $start,
            'ends_at' => $start->addHour(),
            'timezone' => 'Asia/Manila',
            'price_per_player' => '150.00',
            // The database invariant supports any positive capacity; using one
            // here isolates the final-slot race independently of form policy.
            'capacity' => 1,
            'skill_level' => OpenPlaySkillLevel::Any,
            'visibility' => OpenPlayVisibility::Public,
            'status' => OpenPlayStatus::Published,
            'published_at' => now('UTC'),
            'cancellation_cutoff_at' => $start->subHours(12),
        ]);

        $directory = sys_get_temp_dir().'/open-play-race-'.Str::uuid();
        mkdir($directory, 0700);
        DB::disconnect();
        $processes = [];

        foreach ($players as $index => $player) {
            $attempt = $index + 1;
            $pid = pcntl_fork();
            $this->assertNotSame(-1, $pid, 'Unable to fork the Open Play concurrency test.');

            if ($pid === 0) {
                DB::purge();

                while (! file_exists("{$directory}/start")) {
                    usleep(1000);
                }

                try {
                    $request = Request::create('/open-play/join', 'POST');
                    $request->setLaravelSession(app('session')->driver());
                    app(JoinOpenPlay::class)->handle($session, $player, $request);
                    $result = 'held';
                } catch (ValidationException) {
                    $result = 'full';
                } catch (\Throwable $exception) {
                    $result = 'error:'.$exception::class.':'.$exception->getMessage();
                }

                file_put_contents("{$directory}/result-{$attempt}", $result);
                exit(str_starts_with($result, 'error:') ? 1 : 0);
            }

            $processes[] = $pid;
        }

        touch("{$directory}/start");

        foreach ($processes as $pid) {
            pcntl_waitpid($pid, $status);
            $this->assertTrue(pcntl_wifexited($status));
            $this->assertSame(0, pcntl_wexitstatus($status));
        }

        $results = [
            file_get_contents("{$directory}/result-1"),
            file_get_contents("{$directory}/result-2"),
        ];
        DB::purge();
        sort($results);

        $this->assertSame(['full', 'held'], $results);
        $this->assertSame(1, OpenPlayParticipant::query()->count());
        $this->assertSame(1, Payment::query()->count());

        unlink("{$directory}/start");
        unlink("{$directory}/result-1");
        unlink("{$directory}/result-2");
        rmdir($directory);
    }
}

class OpenPlayConcurrencyProvider implements PaymentProvider
{
    public function key(): string
    {
        return 'open-play-concurrency';
    }

    public function mode(): PaymentMode
    {
        return PaymentMode::HostedCheckout;
    }

    public function supportsHostedCheckout(): bool
    {
        return true;
    }

    public function createHostedCheckout(Payment $payment): HostedCheckout
    {
        return new HostedCheckout('https://payments.example.test/'.$payment->reference, 'provider-'.$payment->reference);
    }
}

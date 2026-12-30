<?php

namespace Blax\Invoicing\Tests\Unit;

use Blax\Invoicing\Events\InvoiceIssued;
use Blax\Invoicing\Facades\Invoicing;
use Blax\Invoicing\InvoicingServiceProvider;
use Blax\Invoicing\Listeners\SendInvoiceMail;
use Blax\Invoicing\Tests\Fixtures\FakeOrder;
use Blax\Invoicing\Tests\Fixtures\RemoteDisk;
use Blax\Invoicing\Tests\TestCase;
use Blax\Mail\DTOs\OutboundMail;
use Blax\Mail\MailServiceProvider;
use Blax\Mail\Models\Mailbox;
use Blax\Mail\Models\MailMessage;
use Blax\Mail\Services\MailDispatcher;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;

/**
 * With blax-software/laravel-mail installed and `invoicing.mail.enabled`,
 * InvoiceIssued dispatches an OutboundMail through MailDispatcher.
 */
class SendInvoiceMailTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        if (! class_exists(MailServiceProvider::class)) {
            return [InvoicingServiceProvider::class];
        }

        return [InvoicingServiceProvider::class, MailServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('invoicing.mail.enabled', true);
        $app['config']->set('blax-mail.imap.schedule_enabled', false);
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(MailDispatcher::class)) {
            $this->markTestSkipped('blax-software/laravel-mail is not installed.');
        }
    }

    protected function mailbox(array $overrides = []): Mailbox
    {
        return Mailbox::query()->create(array_merge([
            'name' => 'Billing',
            'email' => 'billing@example.com',
            'from_name' => 'Nirioci',
            'smtp_host' => 'smtp.example.com',
            'smtp_port' => 587,
            'smtp_encryption' => 'tls',
            'smtp_username' => 'billing@example.com',
            'smtp_password' => 'secret',
            'enabled' => true,
        ], $overrides));
    }

    public function test_listener_is_wired_to_invoice_issued(): void
    {
        $listeners = collect(Event::getRawListeners()[InvoiceIssued::class] ?? [])
            ->map(fn ($l) => is_string($l) ? $l : (is_array($l) ? $l[0] : null));

        $this->assertContains(SendInvoiceMail::class, $listeners->all());
    }

    public function test_issuing_dispatches_a_localized_mail_with_the_pdf_attached(): void
    {
        $mailbox = $this->mailbox();
        $captured = null;

        $this->mock(MailDispatcher::class, function ($mock) use (&$captured) {
            $mock->shouldReceive('dispatch')
                ->once()
                ->withArgs(function (OutboundMail $mail) use (&$captured) {
                    $captured = $mail;

                    return true;
                })
                ->andReturn(new MailMessage);
        });

        $invoice = Invoicing::fromOrder(FakeOrder::typical(), ['locale' => 'de']);

        $this->assertNotNull($captured);
        $this->assertTrue($captured->mailbox->is($mailbox));
        $this->assertSame(['anna@example.com'], $captured->to);
        $this->assertSame("Deine Rechnung {$invoice->number} von Nirioci e.U.", $captured->subject);
        $this->assertStringContainsString('Hallo Anna Kowalska', $captured->bodyText);
        $this->assertStringContainsString('60,00 €', $captured->bodyText);
        $this->assertStringContainsString('Hallo Anna Kowalska', $captured->bodyHtml);
        $this->assertCount(1, $captured->attachments);
        $this->assertSame($invoice->number.'.pdf', $captured->attachments[0]->filename);
        $this->assertSame('application/pdf', $captured->attachments[0]->mimeType);
        $this->assertNull($captured->attachments[0]->bytes, 'local PDFs travel by path so the queue payload stays JSON-safe');
        $this->assertSame($invoice->pdf_path, $captured->attachments[0]->path);
        $this->assertStringStartsWith('%PDF-', file_get_contents($captured->attachments[0]->path));
        $this->assertSame((string) $invoice->getKey(), $captured->subjectId);
        $this->assertSame($invoice->number, $captured->meta['invoice_number']);
    }

    public function test_a_storno_is_mailed_with_its_own_subject_and_text(): void
    {
        $this->mailbox();
        $subjects = [];

        $this->mock(MailDispatcher::class, function ($mock) use (&$subjects) {
            $mock->shouldReceive('dispatch')
                ->twice()
                ->withArgs(function (OutboundMail $mail) use (&$subjects) {
                    $subjects[] = [$mail->subject, $mail->bodyText];

                    return true;
                })
                ->andReturn(new MailMessage);
        });

        $invoice = Invoicing::fromOrder(FakeOrder::typical(), ['locale' => 'de']);
        $storno = Invoicing::storno($invoice);

        $this->assertSame("Stornierung deiner Rechnung {$invoice->number} von Nirioci e.U.", $subjects[1][0]);
        $this->assertStringContainsString("Die Stornorechnung {$storno->number} (-60,00 €)", $subjects[1][1]);
    }

    public function test_corrections_can_be_left_out_of_the_mail(): void
    {
        $this->mailbox();
        config()->set('invoicing.mail.corrections', false);

        $this->mock(MailDispatcher::class, function ($mock) {
            $mock->shouldReceive('dispatch')->once()->andReturn(new MailMessage);
        });

        Invoicing::storno(Invoicing::fromOrder(FakeOrder::typical()));
    }

    public function test_configured_mailbox_id_is_preferred(): void
    {
        $this->mailbox(['email' => 'first@example.com']);
        $preferred = $this->mailbox(['email' => 'preferred@example.com']);
        config()->set('invoicing.mail.mailbox', $preferred->id);

        $this->mock(MailDispatcher::class, function ($mock) use ($preferred) {
            $mock->shouldReceive('dispatch')
                ->once()
                ->withArgs(fn ($mail) => $mail->mailbox->is($preferred))
                ->andReturn(new MailMessage);
        });

        Invoicing::fromOrder(FakeOrder::typical());
    }

    public function test_nothing_is_sent_without_a_sending_mailbox_or_buyer_email(): void
    {
        $this->mock(MailDispatcher::class, function ($mock) {
            $mock->shouldNotReceive('dispatch');
        });

        // No mailbox at all.
        Invoicing::fromOrder(FakeOrder::typical());

        // Mailbox present, buyer without e-mail.
        $this->mailbox();
        Invoicing::fromOrder(FakeOrder::typical(['billing_address' => ['name' => 'No Mail'], 'customer' => null]));

        // Mailbox disabled.
        Mailbox::query()->update(['enabled' => false]);
        Invoicing::fromOrder(FakeOrder::typical());

        $this->addToAssertionCount(1);
    }

    public function test_build_produces_english_defaults(): void
    {
        Queue::fake();
        $mailbox = $this->mailbox();
        $invoice = Invoicing::fromOrder(FakeOrder::typical(), ['locale' => 'en']);

        $mail = app(SendInvoiceMail::class)->build($invoice, $mailbox, 'x@example.com');

        $this->assertSame("Your invoice {$invoice->number} from Nirioci e.U.", $mail->subject);
        $this->assertStringContainsString('€ 60.00', $mail->bodyText);
        $this->assertSame(['x@example.com'], $mail->to);

        // The real dispatcher ran on issue (no mock here): the row exists and the
        // sync queue could serialise the path-based attachment.
        $this->assertSame(1, MailMessage::query()->count());
    }

    public function test_a_pdf_on_a_remote_disk_travels_as_bytes(): void
    {
        RemoteDisk::register('archive');
        config()->set('invoicing.storage.disk', 'archive');
        config()->set('invoicing.mail.enabled', false);
        $invoice = Invoicing::fromOrder(FakeOrder::typical());

        $mail = app(SendInvoiceMail::class)->build($invoice, $this->mailbox(), 'x@example.com');

        $this->assertCount(1, $mail->attachments);
        $this->assertNull($mail->attachments[0]->path);
        $this->assertStringStartsWith('%PDF-', $mail->attachments[0]->bytes);
        $this->assertSame($invoice->number.'.pdf', $mail->attachments[0]->filename);
    }

    /** docs/mail.md: an invoice is issued even when mail is misconfigured. */
    public function test_a_failing_dispatch_does_not_stop_the_invoice(): void
    {
        $this->mailbox();
        Exceptions::fake();
        $this->mock(MailDispatcher::class, function ($mock) {
            $mock->shouldReceive('dispatch')->once()->andThrow(new \RuntimeException('queue is down'));
        });

        $invoice = Invoicing::fromOrder(FakeOrder::typical());

        $this->assertTrue($invoice->fresh()->isIssued());
        Exceptions::assertReported(fn (\RuntimeException $e) => $e->getMessage() === 'queue is down');
    }

    public function test_nothing_is_sent_when_mail_is_switched_off_later(): void
    {
        $this->mailbox();
        config()->set('invoicing.mail.enabled', false);
        $this->mock(MailDispatcher::class, fn ($mock) => $mock->shouldNotReceive('dispatch'));

        $this->assertTrue(Invoicing::fromOrder(FakeOrder::typical())->isIssued());
    }
}

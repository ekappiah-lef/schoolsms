<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        // Each email's subject and text (and attachments), for the delivery report.
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Mail\Events\MessageSending::class, function ($e) {
            $m = $e->message;
            if (stripos((string) $m->getSubject(), 'password') !== false) return;   // never keep a password or reset link
            $html = (string) $m->getBody();
            $text = trim(preg_replace("/[ \t]+/", ' ', preg_replace("/\n\s*\n+/", "\n\n", html_entity_decode(strip_tags(preg_replace('#<(style|head)[^>]*>.*?</\1>#si', '', preg_replace('#<br\s*/?>|</p>|</tr>|</h\d>|</div>#i', "\n", $html)))))));
            $files = [];
            foreach ($m->getChildren() as $c) {
                if ($c instanceof \Swift_Attachment) $files[] = $c->getFilename();
            }
            foreach (array_keys((array) $m->getTo()) as $to) {
                \App\Support\Notices::noteSent($to, $m->getSubject()."\n\n".$text.($files ? "\n\nAttached: ".implode(', ', $files) : ''));
            }
        });
    }

    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        if ($this->app->isLocal()) {
            $this->app->register(\Barryvdh\LaravelIdeHelper\IdeHelperServiceProvider::class);
        }
        //
    }
}

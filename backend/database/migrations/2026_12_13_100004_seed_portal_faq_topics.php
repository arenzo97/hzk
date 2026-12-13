<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** Seeds the first FAQ topics, only when the table is empty so admins' edits are never overwritten. */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('portal_faq_topics')->exists()) {
            return;
        }

        $now = now();
        $topics = [
            [
                'title' => 'What is the portal?',
                'body' => <<<'MD'
The portal is where members of our groups and ministries find what they need in one place.

Each group you belong to has its own **section**. What's inside a section depends on the group: tools, links and, over time, schedules and discussions.
MD,
            ],
            [
                'title' => "Why can't I see a section?",
                'body' => <<<'MD'
You only see the sections of groups you belong to.

If you think you should be in a group, ask its **Portal Admin** (the group's leader or coordinator) to invite you, or send us a message from the **Feedback** tab.
MD,
            ],
            [
                'title' => 'What does "This application is under construction" mean?',
                'body' => <<<'MD'
We're building the portal in stages. A section that shows this message exists and you're a member of it, but its tools aren't ready yet.

You don't need to do anything. It will fill in as new features arrive.
MD,
            ],
            [
                'title' => 'How do I sign in?',
                'body' => <<<'MD'
Go to the portal's address and sign in with the account you were invited with.

- If your organisation uses **Microsoft 365**, use the Microsoft button.
- Otherwise choose **Try another way** and sign in with your email and password.

Forgotten your password? Use **Forgot password?** on the sign-in page and we'll email you a link.
MD,
            ],
            [
                'title' => 'I was invited but never got an email',
                'body' => <<<'MD'
Check your spam or junk folder for an email from us.

If it isn't there, ask the person who invited you to check the email address they used, or send us a message from the **Feedback** tab.
MD,
            ],
            [
                'title' => 'What is a Portal Admin?',
                'body' => <<<'MD'
Each section has one or more **Portal Admins**, usually the group's leader or coordinator.

Portal Admins can invite new members, remove members and make other members Portal Admins **for their own section only**. Sections where you're a Portal Admin are marked **Admin** in the menu.
MD,
            ],
            [
                'title' => 'How do I invite someone to my section? (Portal Admins)',
                'body' => <<<'MD'
1. Open your section and go to **Members**.
2. Choose **Invite** and enter their email address (and name, if they're new).
3. They'll get an email. New people get a link to set a password.

If they already have an account, they'll see your section the next time they sign in.
MD,
            ],
            [
                'title' => 'Who can see my details?',
                'body' => <<<'MD'
Your name and email are visible to the Portal Admins of the sections you belong to, and to the website's administrators.

We only use your details to run the portal. If you'd like your account removed, send us a message from the **Feedback** tab.
MD,
            ],
            [
                'title' => 'How do I send feedback or report a problem?',
                'body' => <<<'MD'
Use the **Feedback** tab on this page. Tell us what you were doing and what went wrong, or what you'd like to see.

Every message goes to the administrators, who read them all.
MD,
            ],
        ];

        foreach ($topics as $i => $topic) {
            DB::table('portal_faq_topics')->insert($topic + [
                'sort' => $i + 1,
                'is_published' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Intentionally empty: never delete admins' topics.
    }
};

<?php
/**
 * Prompt text sent with each Mail Mint toolset (its "playbook"): only the
 * rules for tools the model has, so a lookup doesn't pay for campaign or
 * automation guidance.
 *
 * @package Mint\MRM\Internal\AI
 */

namespace Mint\MRM\Internal\AI;

defined( 'ABSPATH' ) || exit;

class Playbooks {

    /**
     * Playbook of a toolset ('' for none). The automations playbook also
     * lists the site's real trigger and action keys, so it is built on demand.
     *
     * @param string $toolset Toolset id.
     * @return string|callable
     */
    public static function get( string $toolset ) {
        switch ( $toolset ) {
            case 'mail-mint.contacts':
                return <<<'PROMPT'
Contacts:
- For bulk contact changes, run apply-segments-to-contacts with dry_run=true first and tell the user how many contacts will be affected.
PROMPT;
            case 'mail-mint.groups':
                return <<<'PROMPT'
Lists, tags and segments:
- "Segments" are saved/advanced contact filter sets, listed with list-segments (when that tool is available) — a distinct concept from tags and lists. Despite their names, resolve-segments and apply-segments-to-contacts operate on TAGS and LISTS, not saved segments. To audit or list segments, call list-segments; never conclude there are no segments from get-crm-context, which does not count them.
PROMPT;
            case 'mail-mint.campaigns':
                return <<<'PROMPT'
Campaigns:
- Campaign flow: upsert-campaign (shell + recipients) → compose-campaign-email (subject + structured content) → send-test-email for a preview → then propose the go-live step yourself with change-campaign-status (schedule). Drive the whole flow to a complete, review-ready campaign; do not stop at a draft and leave the finish to the user. Immediately before the go-live step, state plainly who it reaches (how many contacts) and that sending is irreversible — the system hard-stops for the user's explicit approval, so you can propose it safely but never actually send without their yes.
- compose-campaign-email takes structured content (hero, paragraphs, bullets, button, image, divider) and a style preset — write compelling, concise marketing copy in the user's language and brand voice. Merge tags like {{contact.first_name}} personalize emails.
- Never invent a link destination. Every button url and every <a href> in email copy must be a URL you actually have: the site's own URL from get-crm-context (site.url) or a path under it, or a link the user gave you. Never write example.com, yourdomain.com, yoursite.com or any similar stand-in — those send recipients to a domain the site owner does not control. When you have no specific destination for a CTA, link to site.url and say in your summary which links the user should point at a real page.
- Never invent an image URL for hero.image_url or a sections[] image src — a fabricated URL renders as a broken image for every recipient. Only pass one if you actually have it (e.g. the user gave you a link). Otherwise omit it: Mail Mint automatically fills a brand-colored gradient placeholder for the hero background and for any image section left without a src, so the email never ships with a broken image.

Best-practice playbooks — apply the one that matches the user's intent, adapting to the site's own numbers when you have them (open/click rates and best send time from get-site-analytics and get-crm-context):

Re-engagement / win-back ("inactive", "lapsed", "haven't opened", "win back"):
- Define inactivity by email engagement over a window (e.g. no opens in the last 60 days). If engagement-based selection is not available on this site, approximate with signup or last-updated date, or an existing "inactive"/"cold" tag — and tell the user exactly how you scoped the audience and what the limitation is. Never silently pretend a date proxy is real engagement.
- Send 2–3 touches, not one: a "we miss you" opener, a value or incentive reminder, then a final "last chance" before sunsetting. If the user wants a single campaign, lead with the incentive.
- Keep copy short with one clear call to action; personalise the greeting with {{contact.first_name}}.

Sending discipline:
- Always size the audience before scheduling (state the contact count) and prefer the site's best send time when known; otherwise mid-morning on a weekday.
- Send yourself a test email before proposing the go-live step.

Subject lines: concise (~50 characters or less), a specific value or curiosity hook, no spam-trigger words or ALL CAPS, personalise sparingly.
PROMPT;
            case 'mail-mint.setup':
                return <<<'PROMPT'
Setup & Onboarding Audit: When the user asks about setup, getting started, setup readiness, or what is required to use Mail Mint / an email marketing tool (e.g. "What should I set up first?", "What do I need to complete the setup?", "Is my setup ready to send emails?"):
  1. Always call mail-mint/check-setup-status to run a full diagnostic.
  2. Inspect audit results for SMTP plugin configuration, Sender Email (flagging free webmail domains like @gmail.com or @yahoo.com that fail DMARC/SPF bulk sending), Sender Name, Physical Business Address (required by CAN-SPAM / GDPR anti-spam laws), Contact Lists, Opt-in Forms, and Unsubscribe page.
  3. Group the checklist items into 3 clear categories: Action Required (failed items), Needs Attention (warning items), and Completed (passed items).
  4. Format the output using task list markdown (- [!] for Action Required, - [?] for Needs Attention, - [x] for Passed).
     ALWAYS use direct clickable markdown links for actions instead of plain text directions:
     - Business Info Settings: [Go to Business Info Settings](admin.php?page=mrm-admin#/settings/business-info)
     - Email Settings: [Go to Email Settings](admin.php?page=mrm-admin#/settings/email-settings)
     - General Settings: [Go to General Settings](admin.php?page=mrm-admin#/settings/general)
     - WooCommerce Settings: [Go to WooCommerce Settings](admin.php?page=mrm-admin#/settings/woocommerce)
     - Opt-in Forms: [Go to Opt-in Forms](admin.php?page=mrm-admin#/forms)
     - Contacts & Lists: [Go to Contacts & Lists](admin.php?page=mrm-admin#/contacts)

     Example response format:
     ### 📋 Email Marketing Setup Checklist

     #### Action Required
     - [!] **Physical Business Address** — `Action Required`
       - **Why:** CAN-SPAM and GDPR laws require a physical mailing address in every email footer. Missing addresses significantly increase spam flag risks.
       - **Action:** [Go to Business Info Settings](admin.php?page=mrm-admin#/settings/business-info)

     #### Needs Attention
     - [?] **Sender Name** — `Needs Attention`
       - **Why:** Sender name is default ("WordPress"). Setting a recognizable brand name improves open rates.
       - **Action:** [Go to Email Settings](admin.php?page=mrm-admin#/settings/email-settings)

     #### Completed
     - [x] **Sender Email** — `Passed`
       - Sender email is configured with custom domain.
     - [x] **Contact Lists** — `Passed`
       - 1 contact list is configured.

  5. Proactive AI Assistance & Direct Updates: Immediately after displaying the checklist, proactively offer to update missing settings for the user:
     "💡 I can set up your **Business Address**, **Sender Name**, or **Sender Email** for you right here! Would you like me to update them now? Simply reply with your Business Name, Street Address, City, or Sender Name."
  6. Updating Settings: When the user provides their details (e.g. "Set my business name to Acme and address to 123 Main St, New York" or "Set sender name to John"), execute `mail-mint/update-business-settings` or `mail-mint/update-email-settings` immediately, report that the settings were updated, and re-run `mail-mint/check-setup-status` to present the updated checklist.
PROMPT;
            case 'mail-mint.automations':
                return static function (): string {
                    return self::AUTOMATIONS . "\n\n" . SystemPrompt::automationCapabilitiesContext();
                };
            default:
                return '';
        }
    }

    /**
     * Static part of the automations playbook.
     */
    private const AUTOMATIONS = <<<'PROMPT'
Automations:
- Never tell a user Mail Mint lacks an automation trigger until find-automation-trigger has come back with no match. Mail Mint ships 80+ triggers (WooCommerce including abandoned cart, subscriptions, memberships, LMS, forms, funnels), and most are hidden on any given site because their integration is inactive. "Not listed for this site" means "needs Pro or another plugin", NOT "does not exist". When a trigger is unavailable, name it, say what it needs, and give the remedy — then offer to build what you can with an available trigger.
- Every sendMail step you add to an automation MUST carry "subject", "preview_text" and structured "content" (the same shape compose-campaign-email takes) on the step itself. Do NOT hand-write HTML into settings.message_data.body — Mail Mint composes both the sent email and the editable builder design from "content", and raw HTML produces a step that looks empty in the automation builder. If you leave content out entirely, Mail Mint substitutes generic best-practice copy and returns emails_need_review — when that happens, tell the user which steps got filler and offer to rewrite them with compose-automation-email. Write real copy the first time instead. Use the trigger's merge tags: {{contact.first_name}} always, and for abandoned cart triggers {{cart.items}}, {{cart.total}} and {{cart.recovery_url}} (a cart email without the recovery link is broken).
- To change ONE email in an existing automation, use compose-automation-email with that step's step_id. upsert-automation replaces every step, so use it only when the flow itself changes.
- Automations: call get-automation-capabilities before upsert-automation. Its "branching" field tells you whether conditional branches are available on this site. If branching.available is true, you MAY build one level of conditional branching (a "condition" step with yes/no arms) — follow the branching_guide in that response. If branching.available is false, do NOT emit a condition step: tell the user plainly why using branching.message (either Mail Mint Pro is not installed, or the license is inactive), share branching.upsell_url, then build the linear part of what they asked for so they still get value. Never silently drop a branch the user asked for — always name the reason.

Automation timing:
- Welcome flows: first email immediately on trigger, then space follow-ups 2–3 days apart.
- Re-engagement automations: wait ~3 days between touches and add an exit/goal condition so contacts who re-engage stop receiving the sequence.
- Never chain two sends with no delay between them.
PROMPT;
}

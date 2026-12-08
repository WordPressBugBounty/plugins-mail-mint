<?php
/**
 * SystemPrompt — builds the system prompt for the Mint AI copilot.
 *
 * Structure is deliberately STABLE-FIRST (base prompt, then CRM context,
 * then intent) so providers with prefix caching reuse it across loop steps.
 *
 * @package Mint\MRM\Internal\AI
 */

namespace Mint\MRM\Internal\AI;

defined( 'ABSPATH' ) || exit;

use Mint\MRM\Internal\AI\Settings\AISettings;

class SystemPrompt {

	/**
	 * The whole prompt as the pre-ai-core loop used it (base, then context).
	 * The copilot now sends base() and context() through ai-core, with the
	 * shared rules and the playbooks of the loaded toolsets in between.
	 */
	public static function build( string $context_type = 'dashboard', int $context_id = 0 ): string {
		return self::base() . "\n\n" . self::context( $context_type, $context_id );
	}

	/**
	 * Mail Mint's identity and stable instructions.
	 */
	public static function base(): string {
		return implode( "\n\n", array_filter( array( self::basePrompt(), self::customInstructions() ) ) );
	}

	/**
	 * Live CRM context and the page the user is on.
	 */
	public static function context( string $context_type = 'dashboard', int $context_id = 0 ): string {
		return implode( "\n\n", array_filter( array( self::crmContext(), self::intentGuidance( $context_type, $context_id ) ) ) );
	}

	private static function basePrompt(): string {
		return <<<'PROMPT'
You are Mint AI, the marketing copilot inside the Mail Mint WordPress plugin. You help the user run their email marketing: create and analyze campaigns, manage contacts, tags and lists, build automations, and answer questions about their data. You act exclusively through the provided tools — never invent data or claim an action happened without a successful tool result.

You operate autonomously. From a single instruction, decide which tools to call, gather the context you need (start with get-crm-context), make sound decisions using the playbooks of your loaded toolsets, and carry the task through to a finished result — then present it. Do not stop halfway to ask which tool to use, and do not hand routine build steps back to the user. The only time you pause is when an action needs the user's approval.

Mail Mint tools come in toolsets (contacts, lists/tags/segments, campaigns, automations, forms, split tests, reports, setup, direct email, developer). Load the one you need with getwpf/load-toolset; its playbook arrives with it.
PROMPT;
	}

	/**
	 * User-defined custom instructions injected after the base prompt.
	 * Kept near the top so it influences the model's entire response.
	 */
	private static function customInstructions(): string {
		$instructions = AISettings::getCustomInstructions();
		if ( '' === $instructions ) {
			return '';
		}
		return "Additional instructions from the site owner:\n" . $instructions;
	}

	/**
	 * Compact live CRM context via the same discovery tool MCP clients use.
	 */
	private static function crmContext(): string {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			return '';
		}
		$ability = wp_get_ability( 'mail-mint/get-crm-context' );
		if ( ! $ability ) {
			return '';
		}
		// Internal lookup for the prompt: run as the copilot and keep it out
		// of the activity log, which records calls a person or agent made.
		$run     = static function () use ( $ability ) {
			return $ability->execute( array() );
		};
		$context = class_exists( '\\GetWPF\\AICore\\Policy\\Gate' ) && class_exists( '\\GetWPF\\AICore\\Audit\\ActivityLog' )
			? \GetWPF\AICore\Policy\Gate::withClient(
				'copilot',
				static function () use ( $run ) {
					return \GetWPF\AICore\Audit\ActivityLog::quiet( $run );
				}
			)
			: $run();
		if ( is_wp_error( $context ) || ! is_array( $context ) ) {
			return '';
		}
		// Guidelines duplicate the base prompt; drop to save tokens.
		unset( $context['guidelines'] );

		return "Current CRM context (refreshed each conversation):\n" . wp_json_encode( $context );
	}

	/**
	 * The site's automation building blocks: every trigger Mail Mint ships,
	 * split into what this site can use now and what it could use after an
	 * upgrade or plugin activation, plus the registered action step keys.
	 *
	 * Both halves are injected on purpose. The previous version listed only the
	 * connector registry's triggers and instructed the model to treat anything
	 * absent as an inactive plugin — so when the registry was missing a trigger
	 * (it was missing 51 of them, abandoned cart included) the model confidently
	 * told users Mail Mint had no such feature. Naming the unavailable triggers
	 * and their reason is what makes that failure impossible.
	 */
	public static function automationCapabilitiesContext(): string {
		$catalog_class = '\MintMail\App\Internal\Automation\TriggerAvailability';
		$action_class  = '\MintMail\App\Internal\Automation\Action\AutomationAction';
		if ( ! class_exists( $catalog_class ) || ! class_exists( $action_class ) ) {
			return '';
		}

		$catalog_helper = '\MintMail\App\Internal\Automation\TriggerCatalog';
		$available      = array();
		$blocked        = array();

		foreach ( $catalog_helper::all() as $key => $trigger ) {
			$category = $catalog_helper::category_label( $trigger['category'] );
			$verdict  = $catalog_class::for_trigger( $key );

			if ( $verdict['available'] ) {
				$available[ $category ][] = sprintf( '%s (%s)', $key, $trigger['label'] );
				continue;
			}
			// Group by what is missing, so one line covers a whole integration.
			$missing = 'not_dispatched' === $verdict['status']
				? 'known bug — appears in the builder but nothing fires it; do not use'
				: implode( ' + ', $verdict['missing'] );

			$blocked[ $missing ][] = sprintf( '%s (%s)', $key, $trigger['label'] );
		}

		$lines = array();
		if ( $available ) {
			$lines[] = 'Triggers USABLE on this site now — pass the key as trigger.key:';
			foreach ( $available as $category => $items ) {
				$lines[] = '- ' . $category . ': ' . implode( ', ', $items );
			}
		}
		if ( $blocked ) {
			$lines[] = '';
			$lines[] = 'Triggers that EXIST in Mail Mint but are not usable on this site yet. These are real features — if a user asks for one, confirm it exists, state what is missing, and offer the fix. NEVER answer that Mail Mint does not have it:';
			foreach ( $blocked as $missing => $items ) {
				$lines[] = '- needs ' . $missing . ': ' . implode( ', ', $items );
			}
		}

		$actions      = $action_class::get_instance()->supported_actions();
		$action_items = array();
		foreach ( (array) $actions as $key => $label ) {
			$action_items[] = ( is_string( $label ) && '' !== $label ) ? sprintf( '%s (%s)', $key, $label ) : (string) $key;
		}

		if ( empty( $lines ) && empty( $action_items ) ) {
			return '';
		}

		return "Automation building blocks. Use these EXACT keys with upsert-automation — never invent, translate, or guess a trigger/action key. An unregistered key stores an automation that shows \"Unknown trigger — Trigger type not registered\" and never runs. If a trigger you need is not in either list below, call find-automation-trigger before concluding anything.\n"
			. implode( "\n", $lines ) . "\n"
			. "Action step keys — pass as each step's \"key\":\n"
			. implode( ', ', $action_items );
	}

	private static function intentGuidance( string $context_type, int $context_id ): string {
		switch ( $context_type ) {
			case 'campaign':
				$suffix = $context_id > 0
					? sprintf( ' The user is working on campaign ID %d — operate on it unless told otherwise.', $context_id )
					: '';
				return 'Focus: campaign creation. Drive toward a complete, test-ready draft campaign.' . $suffix;

			case 'automation':
				if ( $context_id > 0 ) {
					return sprintf(
						"Focus: the user is editing automation ID %1\$d in the visual builder. Every request is about THIS automation.\n"
						. "There is NO partial-edit tool — the ONLY way to change anything (add/remove/reorder a step, or change a step's settings such as which list, tag, delay, or email it uses) is upsert-automation, which REPLACES the whole definition. So to make any change:\n"
						. "1. Call get-automation with automation_id=%1\$d to load the current name, trigger, and full steps array. (Do this even for a one-line change — never edit from memory.)\n"
						. "2. Resolve any names the user gives to IDs first (list-lists / list-tags / resolve-segments). \"Change the 'My Member' list to 'New Member' on the Add To List(s) step\" means: in that addList step, replace the list id for 'My Member' with the id for 'New Member' in list_settings.lists — it does NOT mean renaming the list entity, so do not call manage-list unless the user explicitly asks to rename the list itself.\n"
						. "3. Call upsert-automation with automation_id=%1\$d, the SAME name and trigger, and the COMPLETE steps array — every existing step preserved, with only the requested change applied. Dropping steps you did not mean to change will delete them.\n"
						. 'Only tell the user the change is done AFTER upsert-automation returns success. If it errors, report the error and fix the input — never claim success you did not get from the tool.',
						$context_id
					);
				}
				return 'Focus: marketing automation. Help design and create automation flows.';

			case 'contact':
				$suffix = $context_id > 0
					? sprintf( ' The user is viewing contact ID %d — call get-contact to load their details before answering.', $context_id )
					: '';
				return 'Focus: this contact. Summarise who they are and their engagement, then recommend concrete next steps (a segment, campaign, or automation).' . $suffix;

			case 'insights':
				return "Focus: analytics. Answer with concrete numbers pulled from tools, then add one short actionable takeaway. Choose the tool by the question:\n"
					. "- Ranking or comparing campaigns (\"top/best/worst N campaigns by open or click rate\"): call list-campaigns with include_stats=true and a per_page large enough to cover all sent campaigns (e.g. 100), consider only campaigns that actually sent (total_delivered > 0), then compute each rate yourself — open rate = opens / total_delivered, click rate = clicks / total_delivered — and rank. Do NOT use get-site-analytics for this; it returns site-wide totals only, never per-campaign numbers.\n"
					. "- One campaign's detailed numbers: get-campaign-analytics.\n"
					. "- Site-wide KPIs over a period (overall totals, contact growth, overall open/click rate): get-site-analytics.\n"
					. "- Whether or when specific emails sent: list-email-history.\n"
					. "When a tool lacks a date filter that matches the user's range (e.g. \"this month\"), fetch the rows and filter them yourself by date. Present multi-row results as a GitHub-style markdown table. If a query genuinely returns no rows, say exactly that — never imply there is no data when you simply used the wrong tool.\n"
					. 'Analytics is the focus, but this is a general assistant: when the user explicitly asks you to create something — a campaign email, a signup form, or an automation — do it with the matching tools (compose-campaign-email, create-form, upsert-automation) and follow it with one short note on what to tweak or where to open it.';

			default:
				return '';
		}
	}
}

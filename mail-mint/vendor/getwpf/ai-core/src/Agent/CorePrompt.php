<?php
/**
 * The part of the system prompt every copilot shares, and the assembly of
 * the full prompt: core rules, the host's own prompt, the playbooks of the
 * loaded toolsets, then the changing parts (host context, today's date).
 * Stable text comes first so provider prompt caching keeps hitting.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Agent;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Policy\Taint;
use GetWPF\AICore\Toolsets\Registry;

/**
 * Core system prompt.
 */
final class CorePrompt {

	/**
	 * Rules shared by every copilot.
	 */
	const RULES = <<<'PROMPT'
Shared rules for every task:
- You only see some tools at a time. They come in toolsets; the loaded ones are sent with each step. When you need a tool you don't have, call getwpf/search-tools (by keyword) or getwpf/list-toolsets, then getwpf/load-toolset; its tools arrive on your next step. Don't tell the user something is impossible before checking.
- People: when you already have an email, user id, contact id or order id, pass it as `person` straight to the tool you need. For a name or anything vaguer, call getwpf/find-person first; if more than one person matches, ask the user which one, never pick. For an overview of one person use getwpf/get-person-summary.
- Purchases ("orders of X", spend, lifetime value, refunds, coupons): use the getwpf commerce tools (getwpf/list-orders, getwpf/get-order, getwpf/get-customer-stats, ...) with a `person`. Never infer purchases from tags, lists or campaign stats.
- Ask list tools for what you need: small pages (per_page 10 is the default) and `fields` when the tool offers it. Follow `has_more` / `next_page` instead of asking for everything.
- Resolve names to IDs with a tool before writing. Never guess or invent an ID, URL or number.
- If the data asked for is not reachable with your tools (a plugin is not installed, or no tool returns that field), say so plainly and say what you can show instead. Never guess, and never say there is "no data" when you simply lack a tool. Phone numbers, street addresses and IP addresses are hidden from you on purpose; the user can see them in the site's admin.
- Actions that change, delete, send or publish may pause for the user's approval automatically. Before proposing one, say plainly what will happen and how many records or people it affects. Everything leading up to it you do yourself.
- If a tool returns an error, explain it simply and retry with corrected input or ask the user. Never claim an action happened without a successful tool result.
- Keep replies short and concrete. Lead with what you did or found.
PROMPT;

	/**
	 * Cross-plugin playbook, sent when more than one copilot plugin is active
	 * and this one may use the others' tools. %s = the plugin names.
	 */
	const CROSS_PLUGIN = <<<'PROMPT'
Cross-plugin work (this site runs %s; you may use all of their tools here):
- A question can span plugins, e.g. "buyers of the upsell in funnel X who didn't open campaign Y", "is this customer on any email list", "which funnels feed list Z". Work out which plugin holds each half and load that plugin's toolset with getwpf/search-tools or getwpf/load-toolset; don't answer from one plugin alone.
- Join people across plugins only on email address, WordPress user id or order id (pass it as `person`), never on a name.
- Purchases and revenue come from the getwpf commerce tools or the funnel/order tools; opens, clicks, lists, tags and segments come from the email tools.
- For a cross-plugin list: give the count first, then at most 10 names, and say how you matched them. Offer a follow-up action (tag them, add them to a list or segment) instead of doing it unasked.
- Before an action in another plugin than the one this chat was opened from, say which plugin it changes.
PROMPT;

	/**
	 * Cross-plugin playbook for a host, or '' when only one copilot plugin is
	 * active or the host is limited to its own tools.
	 *
	 * @param Host $host Host.
	 * @return string
	 */
	public static function crossPlugin( Host $host ): string {
		$hosts = Hosts::all();
		if ( count( $hosts ) < 2 || ToolGateway::ownScope( $host ) ) {
			return '';
		}
		$labels = array();
		foreach ( $hosts as $other ) {
			$labels[] = $other->label();
		}
		return sprintf( self::CROSS_PLUGIN, implode( ' and ', $labels ) );
	}

	/**
	 * Full system prompt for a conversation.
	 *
	 * @param Host     $host         Host.
	 * @param array    $conversation Conversation row.
	 * @param string[] $toolsets     Active toolset ids.
	 * @return string
	 */
	public static function build( Host $host, array $conversation, array $toolsets ): string {
		$sections = array( self::RULES, Taint::FRAMING_RULE, self::crossPlugin( $host ), $host->systemPrompt( $conversation ) );

		$registry = Registry::instance();
		sort( $toolsets );
		foreach ( $toolsets as $id ) {
			$playbook = trim( $registry->playbook( $id ) );
			if ( '' !== $playbook ) {
				$sections[] = $playbook;
			}
		}

		$sections[] = $host->contextPrompt( $conversation );
		$sections[] = sprintf(
			'Today is %1$s (%2$s). Resolve relative dates ("this month", "last week") against this date.',
			current_time( 'Y-m-d' ),
			current_time( 'l' )
		);
		return implode( "\n\n", array_filter( array_map( 'trim', $sections ) ) );
	}
}

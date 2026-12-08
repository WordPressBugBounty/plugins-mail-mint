<?php
/**
 * ProviderInterface: contract every AI provider adapter implements.
 *
 * The agent loop speaks one NORMALISED dialect; adapters translate to and
 * from each provider's wire format.
 *
 * Normalised message:
 *   role 'user'      : { text: string }
 *   role 'assistant' : { text: string, tool_calls: [ {id, name, arguments:object} ] }
 *   role 'tool'      : { tool_call_id: string, name: string, content: string, is_error: bool }
 *
 * Assistant messages may carry provider-native blocks in meta['raw'] (for
 * example Anthropic thinking blocks) which adapters replay verbatim when
 * rebuilding history for the SAME provider.
 *
 * Normalised response from chat():
 *   {
 *     text:        string,
 *     tool_calls:  [ {id, name, arguments:object} ],
 *     stop_reason: 'end_turn'|'tool_use'|'max_tokens',
 *     raw:         provider-native assistant payload for history replay,
 *     usage:       { input_tokens:int, output_tokens:int }
 *   }
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Providers;

defined( 'ABSPATH' ) || exit;

/**
 * Provider adapter contract.
 */
interface ProviderInterface {

	/**
	 * Run one model turn.
	 *
	 * @param string $system         System prompt.
	 * @param array  $messages       Normalised message list (each: role, content, meta).
	 * @param array  $tools          Normalised tool defs: [ {name, description, input_schema} ].
	 * @param bool   $force_tool_use Force a tool call instead of a text-only reply.
	 * @return array|\WP_Error Normalised response.
	 */
	public function chat( string $system, array $messages, array $tools, bool $force_tool_use = false );

	/**
	 * Run one model turn, delivering assistant TEXT to $on_delta as it becomes
	 * available. $on_delta may be called zero, one or many times, never with
	 * tool arguments, and always before this method returns. The return value
	 * has the same shape as chat(); a provider without a real streaming
	 * transport runs chat() and hands the whole reply to $on_delta once.
	 *
	 * @param string   $system         System prompt.
	 * @param array    $messages       Normalised message list.
	 * @param array    $tools          Normalised tool defs.
	 * @param callable $on_delta       function( string $text_chunk ): void.
	 * @param bool     $force_tool_use Force a tool call instead of a text-only reply.
	 * @return array|\WP_Error Normalised response, same shape as chat().
	 */
	public function chatStream( string $system, array $messages, array $tools, callable $on_delta, bool $force_tool_use = false );

	/**
	 * Cheap live credential check.
	 *
	 * @return true|\WP_Error
	 */
	public function validateKey();

	/**
	 * Provider slug ('anthropic' | 'openai' | 'gemini' | 'wordpress_ai').
	 *
	 * @return string
	 */
	public function slug(): string;
}

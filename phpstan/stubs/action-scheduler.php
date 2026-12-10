<?php
/**
 * Minimal stubs for Action Scheduler, which ships inside WooCommerce and has no stub package.
 * Only the functions this plugin uses are declared. Add to this file rather than silencing errors.
 */

/**
 * @param  int              $timestamp
 * @param  string           $hook
 * @param  array<int,mixed> $args
 * @param  string           $group
 * @param  bool             $unique
 * @param  int              $priority
 * @return int Action ID, or 0 on failure.
 */
function as_schedule_single_action( $timestamp, $hook, $args = array(), $group = '', $unique = false, $priority = 10 ) {}

/**
 * @param  int              $timestamp
 * @param  int              $interval_in_seconds
 * @param  string           $hook
 * @param  array<int,mixed> $args
 * @param  string           $group
 * @param  bool             $unique
 * @param  int              $priority
 * @return int Action ID, or 0 on failure.
 */
function as_schedule_recurring_action( $timestamp, $interval_in_seconds, $hook, $args = array(), $group = '', $unique = false, $priority = 10 ) {}

/**
 * @param  string                $hook
 * @param  array<int,mixed>|null $args
 * @param  string                $group
 * @return bool
 */
function as_has_scheduled_action( $hook, $args = null, $group = '' ) {}

/**
 * @param  string                $hook
 * @param  array<int,mixed>|null $args
 * @param  string                $group
 * @return void
 */
function as_unschedule_all_actions( $hook = '', $args = array(), $group = '' ) {}

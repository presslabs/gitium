<?php
/**
 * Gitium provides automatic git version control and deployment for
 * your plugins and themes integrated into wp-admin.
 *
 * Copyright (C) 2014-2025 PRESSINFRA SRL <ping@presslabs.com>
 *
 * Gitium is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * any later version.
 *
 * Gitium is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with Gitium. If not, see <http://www.gnu.org/licenses/>.
 *
 * @package         Gitium
 */

class Test_Gitium_Merge_Lock extends Gitium_UnitTestCase {

	private function _remote_head() {
		return trim( shell_exec( 'git --git-dir=' . escapeshellarg( $this->remote_repo ) . ' rev-parse HEAD 2>/dev/null' ) );
	}

	// a separate handle on the lock file conflicts with gitium_acquire_merge_lock()
	private function _try_lock() {
		$lock_path   = apply_filters( 'gitium_lock_path', sys_get_temp_dir() . '/.gitium-lock' );
		$lock_handle = fopen( $lock_path, 'w+' );
		if ( ! flock( $lock_handle, LOCK_EX | LOCK_NB ) ) {
			fclose( $lock_handle );
			return false;
		}
		return $lock_handle;
	}

	private function _unlock( $lock_handle ) {
		flock( $lock_handle, LOCK_UN );
		fclose( $lock_handle );
	}

	/**
	 * Another merge holds the lock: nothing is merged or pushed
	 */
	function test_merge_and_push_gives_up_while_merge_lock_is_held() {
		global $git;

		$this->_add_changes_locally( 'local', true );
		$commit      = key( $git->get_last_commits( 1 ) );
		$remote_head = $this->_remote_head();
		$branch      = $git->get_local_branch();

		$lock_handle = $this->_try_lock();
		$this->assertNotFalse( $lock_handle );

		// the lock wait is then 10s
		$max_execution_time = ini_get( 'max_execution_time' );
		ini_set( 'max_execution_time', 0 );
		try {
			// @: the timeout warning would be an exception
			$merged = @gitium_merge_and_push( array( $commit ) );
		} finally {
			ini_set( 'max_execution_time', $max_execution_time );
			$this->_unlock( $lock_handle );
		}

		$this->assertFalse( $merged );
		$this->assertEquals( $remote_head, $this->_remote_head() );
		$this->assertEquals( $branch, $git->get_local_branch() );
	}

	/**
	 * The fetch fails: the lock is released, the next merge isn't blocked
	 */
	function test_merge_and_push_releases_the_lock_when_the_fetch_fails() {
		global $git;

		$this->_add_changes_locally( 'local', true );
		$commit = key( $git->get_last_commits( 1 ) );

		exec( 'rm -rf ' . escapeshellarg( $this->remote_repo ) );
		$this->assertFalse( gitium_merge_and_push( array( $commit ) ) );

		$lock_handle = $this->_try_lock();
		$this->assertNotFalse( $lock_handle, 'The merge lock was not released' );
		$this->_unlock( $lock_handle );
	}
}

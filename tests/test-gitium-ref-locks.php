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

require_once 'gitium-unittestcase.php';

class Test_Gitium_Ref_Locks extends Gitium_UnitTestCase {

	private $git_dir = '';

	public function setup() {
		parent::setup();
		$this->git_dir = dirname( WP_CONTENT_DIR ) . '/.git';
	}

	// a lock like the one a killed git process leaves behind, $age seconds old
	private function _put_lock( $path, $age ) {
		$lock = "$this->git_dir/$path";
		if ( ! is_dir( dirname( $lock ) ) ) {
			mkdir( dirname( $lock ), 0777, true );
		}
		touch( $lock, time() - $age );
		return $lock;
	}

	private function _rev_parse( $repo, $rev ) {
		return trim( shell_exec( 'git -C ' . escapeshellarg( $repo ) . ' rev-parse ' . escapeshellarg( $rev ) ) );
	}

	private function _local_branches() {
		exec( 'git -C ' . escapeshellarg( dirname( WP_CONTENT_DIR ) ) . " for-each-ref --format='%(refname:short)' refs/heads", $branches );
		return $branches;
	}

	function test_remove_stale_locks() {
		global $git;

		$stale = array(
			$this->_put_lock( 'HEAD.lock', 900 ),
			$this->_put_lock( 'packed-refs.lock', 900 ),
			$this->_put_lock( 'CHERRY_PICK_HEAD.lock', 900 ),
			$this->_put_lock( 'refs/heads/merge_local.lock', 900 ),
			$this->_put_lock( 'refs/heads/release/1.0.lock', 900 ),
			$this->_put_lock( 'refs/remotes/origin/master.lock', 900 ),
			$this->_put_lock( 'refs/remotes/origin/feature/x.lock', 900 ),
			$this->_put_lock( 'refs/tags/v1.lock', 900 ),
		);
		$recent      = $this->_put_lock( 'refs/heads/master.lock', 10 );
		$maintenance = $this->_put_lock( 'gitium-maintenance.lock', 900 );

		$this->assertEquals( count( $stale ), $git->remove_stale_locks() );
		foreach ( $stale as $lock ) {
			$this->assertFalse( file_exists( $lock ), "$lock was not removed" );
		}
		$this->assertTrue( file_exists( $recent ) );
		$this->assertTrue( file_exists( $maintenance ) );
		unlink( $recent );
		unlink( $maintenance );
	}

	/**
	 * A stale `refs/heads/merge_local.lock` made every merge keep the local branch, behind the remote
	 * one, so the push was rejected as non-fast-forward and the remote changes never got on the site
	 */
	function test_merge_with_stale_merge_local_lock() {
		global $git;

		$this->_add_changes_remotely( 'remote', true );
		$lock = $this->_put_lock( 'refs/heads/merge_local.lock', 900 );
		$this->_start_new_request();

		$this->assertTrue( gitium_merge_and_push( array() ), 'Merge & push failed: ' . $git->get_last_error() );
		$this->assertFalse( file_exists( $lock ) );
		$this->assertStringEqualsFile( $this->local_file, 'remote' . PHP_EOL );
		$this->assertEquals( $this->_rev_parse( $this->remote_repo, 'master' ), $this->_rev_parse( dirname( WP_CONTENT_DIR ), 'HEAD' ) );
		$this->assertEquals( array( 'master' ), $this->_local_branches() );
	}

	/**
	 * A recent lock may belong to a git that is still working: the merge fails with the real error,
	 * nothing is pushed and the local branch is left as it was
	 */
	function test_merge_fails_with_recent_merge_local_lock() {
		global $git;

		wp_clear_scheduled_hook( 'gitium_merge_retry' );
		$this->_add_changes_remotely( 'remote', true );
		$this->_add_changes_locally( 'local', true );
		$local_head  = $this->_rev_parse( dirname( WP_CONTENT_DIR ), 'HEAD' );
		$remote_head = $this->_rev_parse( $this->remote_repo, 'master' );
		$lock        = $this->_put_lock( 'refs/heads/merge_local.lock', 10 );

		$this->assertFalse( gitium_merge_and_push( array() ) );
		$this->assertContains( 'merge_local.lock', $git->get_last_error() );
		$this->assertNotContains( 'non-fast-forward', $git->get_last_error() );
		$this->assertEquals( $local_head, $this->_rev_parse( dirname( WP_CONTENT_DIR ), 'HEAD' ) );
		$this->assertEquals( $remote_head, $this->_rev_parse( $this->remote_repo, 'master' ) );
		$this->assertEquals( array( 'master' ), $this->_local_branches() );
		$this->assertNotFalse( wp_next_scheduled( 'gitium_merge_retry' ) );
		unlink( $lock );
	}

	/**
	 * An index.lock held by a git command of another process (e.g. a WP-CLI commit, made outside the
	 * merge lock) stops the merge cleanly: it's retried from WP-Cron, so it doesn't wait for the next
	 * deploy or update
	 */
	function test_merge_stopped_by_a_held_index_lock_is_retried() {
		global $git;

		wp_clear_scheduled_hook( 'gitium_merge_retry' );
		$this->_add_changes_remotely( 'remote', true );
		$this->_add_changes_locally( 'local', true );
		$remote_head = $this->_rev_parse( $this->remote_repo, 'master' );
		$lock        = $this->_put_lock( 'index.lock', 10 );

		$this->assertFalse( gitium_merge_and_push( array() ) );
		$this->assertContains( "index.lock': File exists", $git->get_last_error() );
		$this->assertEquals( $remote_head, $this->_rev_parse( $this->remote_repo, 'master' ) );
		$this->assertEquals( array( 'master' ), $this->_local_branches() );
		$this->assertNotFalse( wp_next_scheduled( 'gitium_merge_retry' ) );

		// the other git command is over
		unlink( $lock );
		wp_clear_scheduled_hook( 'gitium_merge_retry' );
		$this->_start_new_request();
		do_action( 'gitium_merge_retry' );

		$this->assertStringEqualsFile( $this->local_file, 'local' . PHP_EOL );
		$this->assertEquals( $this->_rev_parse( $this->remote_repo, 'master' ), $this->_rev_parse( dirname( WP_CONTENT_DIR ), 'HEAD' ) );
		$this->assertFalse( wp_next_scheduled( 'gitium_merge_retry' ) );
	}

	// a merge that fails for another reason isn't retried: it would fail again every minute
	function test_merge_failure_without_a_held_lock_is_not_retried() {
		global $git;

		wp_clear_scheduled_hook( 'gitium_merge_retry' );
		$git->set_last_error( 'fatal: Could not read from remote repository.' );
		gitium_retry_if_git_lock_held();

		$this->assertFalse( wp_next_scheduled( 'gitium_merge_retry' ) );
	}

	/**
	 * A recent lock on the local branch makes the merge fail after the rename to 'merge_local':
	 * the local branch must get its name back, with its commits
	 */
	function test_merge_fails_with_recent_local_branch_lock() {
		global $git;

		$this->_add_changes_remotely( 'remote', true );
		$this->_add_changes_locally( 'local', true );
		$local_head = $this->_rev_parse( dirname( WP_CONTENT_DIR ), 'HEAD' );
		$lock       = $this->_put_lock( 'refs/heads/master.lock', 10 );

		$this->assertFalse( $git->merge_with_accept_mine() );
		$this->assertContains( 'master.lock', $git->get_last_error() );
		unlink( $lock );

		$this->assertEquals( 'master', $git->get_local_branch() );
		$this->assertEquals( $local_head, $this->_rev_parse( dirname( WP_CONTENT_DIR ), 'HEAD' ) );
		$this->assertEquals( array( 'master' ), $this->_local_branches() );
	}

	/**
	 * A 'merge_local' branch left by a killed merge is kept aside and the merge goes on
	 */
	function test_merge_with_leftover_merge_local_branch() {
		global $git;

		$this->_add_changes_remotely( 'remote', true );
		exec( 'git -C ' . escapeshellarg( dirname( WP_CONTENT_DIR ) ) . ' branch merge_local' );
		$leftover = $this->_rev_parse( dirname( WP_CONTENT_DIR ), 'merge_local' );

		$this->assertTrue( gitium_merge_and_push( array() ), 'Merge & push failed: ' . $git->get_last_error() );
		$this->assertStringEqualsFile( $this->local_file, 'remote' . PHP_EOL );

		$branches = $this->_local_branches();
		$this->assertCount( 2, $branches );
		$this->assertContains( 'master', $branches );
		$backup = current( array_diff( $branches, array( 'master' ) ) );
		$this->assertStringStartsWith( 'merge_local-', $backup );
		$this->assertEquals( $leftover, $this->_rev_parse( dirname( WP_CONTENT_DIR ), $backup ) );
	}

	/**
	 * A merge with conflicts it can't resolve gives the local branch its name and commits back, keeps
	 * the uncommitted edits and leaves no 'merge_local' behind (`checkout -b merge_local` always failed)
	 */
	function test_merge_conflict_restores_local_branch() {
		global $git;

		$edited = $this->_add_untracked_changes_locally( 'base' );
		$git->add();
		$git->commit( 'Add a file' );
		$this->assertTrue( gitium_merge_and_push( array() ), 'Merge & push failed: ' . $git->get_last_error() );

		$this->_add_changes_remotely( 'remote', true );
		$this->_add_changes_locally( 'local', true );
		$local_head = $this->_rev_parse( dirname( WP_CONTENT_DIR ), 'HEAD' );
		$git->fetch_ref();
		file_put_contents( $edited, 'edited' . PHP_EOL );

		// the conflicts of the cherry-pick are left unresolved
		$wrapper = new class( dirname( WP_CONTENT_DIR ) ) extends Git_Wrapper {
			function successfully_merged() {
				return false;
			}
		};
		$this->assertFalse( $wrapper->merge_with_accept_mine() );
		$this->assertNotEmpty( $wrapper->get_last_error() );
		$this->assertEquals( 'master', $wrapper->get_local_branch() );
		$this->assertEquals( $local_head, $this->_rev_parse( dirname( WP_CONTENT_DIR ), 'HEAD' ) );
		$this->assertEquals( array( 'master' ), $this->_local_branches() );
		$this->assertStringEqualsFile( $edited, 'edited' . PHP_EOL );
	}

	/**
	 * The local changes are committed outside the merge lock: a commit made by another request between
	 * `git branch -m merge_local` and the checkout of the local branch landed on 'merge_local' only, was
	 * not picked and was deleted with `git branch -D merge_local`, its files reverted by the checkout
	 */
	function test_commit_made_during_the_merge_is_merged() {
		$this->_add_changes_remotely( 'remote', true );
		$this->_add_changes_locally( 'local', true );
		$late_file = dirname( $this->local_file ) . '/late.txt';
		$this->delete_on_teardown[] = $late_file;

		// another request commits right before the merge checks out the local branch
		$wrapper = new class( dirname( WP_CONTENT_DIR ) ) extends Git_Wrapper {
			public $late_file = '';
			public $late_commit = '';
			protected function _call( ...$args ) {
				if ( 'checkout' == $args[0] && ! $this->late_commit && 'merge_local' == trim( shell_exec( 'git -C ' . escapeshellarg( dirname( WP_CONTENT_DIR ) ) . ' rev-parse --abbrev-ref HEAD' ) ) ) {
					file_put_contents( $this->late_file, 'late' . PHP_EOL );
					$repo = escapeshellarg( dirname( WP_CONTENT_DIR ) );
					exec( "git -C $repo add -A && git -C $repo commit -q -m 'Commit made during the merge'" );
					$this->late_commit = trim( shell_exec( "git -C $repo rev-parse HEAD" ) );
				}
				return parent::_call( ...$args );
			}
		};
		$wrapper->late_file = $late_file;

		$this->assertTrue( $wrapper->fetch_ref() );
		$this->assertTrue( $wrapper->merge_with_accept_mine(), 'Merge failed: ' . $wrapper->get_last_error() );
		$this->assertNotEmpty( $wrapper->late_commit, 'the late commit was not made' );
		$this->assertTrue( $wrapper->push(), 'Push failed: ' . $wrapper->get_last_error() );

		$this->assertStringEqualsFile( $late_file, 'late' . PHP_EOL );
		$this->assertStringEqualsFile( $this->local_file, 'local' . PHP_EOL ); // accept mine
		$this->assertEquals( array( 'master' ), $this->_local_branches() );
		$this->assertEquals( $this->_rev_parse( $this->remote_repo, 'master' ), $this->_rev_parse( dirname( WP_CONTENT_DIR ), 'HEAD' ) );
		exec( 'git -C ' . escapeshellarg( $this->remote_repo ) . ' log --format=%s master', $subjects );
		$this->assertContains( 'Commit made during the merge', $subjects );
	}

	/**
	 * A commit on 'merge_local' that the merge didn't pick (made after it looked for them) is never deleted
	 * with `git branch -D`: the branch is kept aside and shown in the notice of the kept commits
	 */
	function test_unpicked_merge_local_commit_is_kept_aside() {
		delete_option( 'gitium_kept_merge_commits' );
		$this->_add_changes_remotely( 'remote', true );
		$this->_add_changes_locally( 'local', true );

		// a commit is added to 'merge_local' while the merge cherry-picks on the local branch
		$wrapper = new class( dirname( WP_CONTENT_DIR ) ) extends Git_Wrapper {
			public $late_commit = '';
			protected function _call( ...$args ) {
				if ( 'cherry-pick' == $args[0] && ! $this->late_commit ) {
					$repo = escapeshellarg( dirname( WP_CONTENT_DIR ) );
					$tree = trim( shell_exec( "git -C $repo rev-parse 'merge_local^{tree}'" ) );
					$this->late_commit = trim( shell_exec( "git -C $repo commit-tree $tree -p merge_local -m 'Unpicked commit'" ) );
					exec( "git -C $repo update-ref refs/heads/merge_local {$this->late_commit}" );
				}
				return parent::_call( ...$args );
			}
		};

		$this->assertTrue( $wrapper->fetch_ref() );
		$this->assertTrue( $wrapper->merge_with_accept_mine(), 'Merge failed: ' . $wrapper->get_last_error() );
		$this->assertNotEmpty( $wrapper->late_commit, 'the unpicked commit was not made' );

		$branches = $this->_local_branches();
		$this->assertCount( 2, $branches );
		$this->assertContains( 'master', $branches );
		$kept = current( array_diff( $branches, array( 'master' ) ) );
		$this->assertStringStartsWith( 'merge_local-', $kept );
		$this->assertEquals( $wrapper->late_commit, $this->_rev_parse( dirname( WP_CONTENT_DIR ), $kept ) );
		$this->assertEquals( array( $kept => 1 ), get_option( 'gitium_kept_merge_commits' ) );
		delete_option( 'gitium_kept_merge_commits' );
	}

	private function _git( $args ) {
		exec( 'git -C ' . escapeshellarg( dirname( WP_CONTENT_DIR ) ) . " $args 2>&1", $output, $return );
		return $return;
	}

	/**
	 * A merge killed after `git branch -m merge_local` and `git branch master origin/master` left
	 * HEAD on 'merge_local': every merge failed and the remote changes never got on the site
	 */
	function test_merge_with_head_left_on_merge_local() {
		global $git;

		$this->_add_changes_remotely( 'remote', true );
		$this->_add_changes_locally( 'local', true );
		$git->fetch_ref();
		$this->_git( 'branch -m merge_local' );
		$this->_git( 'branch master origin/master' );
		$this->assertEquals( 'merge_local', $git->get_local_branch() );

		$this->assertTrue( gitium_merge_and_push( array() ), 'Merge & push failed: ' . $git->get_last_error() );
		$this->assertEquals( 'master', $git->get_local_branch() );
		$this->assertEquals( array( 'master' ), $this->_local_branches() );
		$this->assertStringEqualsFile( $this->local_file, 'local' . PHP_EOL ); // accept mine
		$this->assertEquals( $this->_rev_parse( $this->remote_repo, 'master' ), $this->_rev_parse( dirname( WP_CONTENT_DIR ), 'HEAD' ) );
	}

	/**
	 * Killed right after `git branch -m merge_local`, before the local branch was created again
	 */
	function test_merge_with_head_left_on_merge_local_without_local_branch() {
		global $git;

		$this->_add_changes_remotely( 'remote', true );
		$this->_git( 'branch -m merge_local' );

		$this->assertTrue( gitium_merge_and_push( array() ), 'Merge & push failed: ' . $git->get_last_error() );
		$this->assertEquals( array( 'master' ), $this->_local_branches() );
		$this->assertStringEqualsFile( $this->local_file, 'remote' . PHP_EOL );
	}

	/**
	 * A local branch with commits of its own next to a 'merge_local' HEAD isn't replaced
	 */
	function test_merge_stops_when_local_branch_has_own_commits() {
		global $git;

		$this->_add_changes_locally( 'local', true );
		$this->_git( 'branch -m merge_local' );
		$this->_git( 'checkout -q -b master origin/master' );
		$this->_add_changes_locally( 'other', true );
		$master = $this->_rev_parse( dirname( WP_CONTENT_DIR ), 'master' );
		$this->_git( 'checkout -q merge_local' );
		$merge_local = $this->_rev_parse( dirname( WP_CONTENT_DIR ), 'merge_local' );

		$this->assertFalse( $git->merge_with_accept_mine() );
		$this->assertContains( 'checked by hand', $git->get_last_error() );
		$this->assertEquals( 'merge_local', $git->get_local_branch() );
		$this->assertEquals( $master, $this->_rev_parse( dirname( WP_CONTENT_DIR ), 'master' ) );
		$this->assertEquals( $merge_local, $this->_rev_parse( dirname( WP_CONTENT_DIR ), 'merge_local' ) );
	}

	// what the webhook and the Status page do: commit the local changes, then merge and push
	private function _commit_and_merge() {
		global $git;

		$commits = array();
		if ( $git->is_dirty() && $git->add() > 0 ) {
			$commits[] = $git->commit( 'Merged changes' );
		}
		return gitium_merge_and_push( $commits );
	}

	// another request holding the merge lock: a separate handle on the lock file conflicts with it
	private function _hold_merge_lock() {
		$handle = fopen( gitium_merge_lock_path(), 'w+' );
		$this->assertTrue( flock( $handle, LOCK_EX | LOCK_NB ) );
		return $handle;
	}

	/**
	 * A cherry-pick left with conflicts by a killed merge was ended by the commit of the local changes,
	 * done before the merge, and its files were pushed with the conflict markers in them. The merge lock
	 * is free, so no merge is running: it's aborted on the first git command of the request.
	 */
	function test_cherry_pick_of_killed_merge_is_aborted_before_the_commit() {
		global $git;

		$this->_add_changes_remotely( 'remote', true );
		$this->_add_changes_locally( 'local', true );
		$git->fetch_ref();
		$this->assertNotEquals( 0, $this->_git( 'cherry-pick origin/master' ) );
		$this->_start_new_request();

		$this->assertTrue( $this->_commit_and_merge(), 'Merge & push failed: ' . $git->get_last_error() );
		$this->assertFileNotExists( "$this->git_dir/CHERRY_PICK_HEAD" );
		$this->assertStringEqualsFile( $this->local_file, 'local' . PHP_EOL );
		$this->assertEquals( $this->_rev_parse( $this->remote_repo, 'master' ), $this->_rev_parse( dirname( WP_CONTENT_DIR ), 'HEAD' ) );
		$this->assertNotContains( '<<<<<<<', shell_exec( 'git -C ' . escapeshellarg( $this->remote_repo ) . " show master:{$this->work_fname}" ) );
	}

	/**
	 * A merge killed in the middle of its cherry-picks: the local branch gets all its commits back
	 * from 'merge_local', and not only the ones picked before the merge was killed
	 */
	function test_cherry_pick_of_killed_merge_restores_merge_local() {
		global $git;

		$this->_add_changes_remotely( 'remote', true );
		$other = $this->_add_untracked_changes_locally( 'other' );
		$git->add();
		$git->commit( 'Add another file' );
		$this->_add_changes_locally( 'local', true );
		$git->fetch_ref();

		// the merge was killed on the conflict of its second cherry-pick
		$this->_git( 'branch -m merge_local' );
		$this->_git( 'checkout -q -b master origin/master' );
		$this->assertEquals( 0, $this->_git( 'cherry-pick merge_local~1' ) );
		$this->assertNotEquals( 0, $this->_git( 'cherry-pick merge_local' ) );
		$this->_start_new_request();

		$this->assertTrue( $this->_commit_and_merge(), 'Merge & push failed: ' . $git->get_last_error() );
		$this->assertEquals( array( 'master' ), $this->_local_branches() );
		$this->assertStringEqualsFile( $this->local_file, 'local' . PHP_EOL );
		$this->assertStringEqualsFile( $other, 'other' . PHP_EOL );
		$this->assertEquals( $this->_rev_parse( $this->remote_repo, 'master' ), $this->_rev_parse( dirname( WP_CONTENT_DIR ), 'HEAD' ) );
	}

	/**
	 * While another request holds the merge lock, its cherry-pick is left alone, nothing is committed
	 * or merged, and the merge is retried from WP-Cron once the lock is free
	 */
	function test_merge_is_retried_when_another_merge_runs() {
		global $git;

		wp_clear_scheduled_hook( 'gitium_merge_retry' );
		$this->_add_changes_remotely( 'remote', true );
		$this->_add_changes_locally( 'local', true );
		$git->fetch_ref();
		$remote_head = $this->_rev_parse( $this->remote_repo, 'master' );
		$this->assertNotEquals( 0, $this->_git( 'cherry-pick origin/master' ) );
		$lock = $this->_hold_merge_lock();
		$this->_start_new_request();

		$this->assertFalse( $this->_commit_and_merge() );
		$this->assertContains( 'Another Gitium merge is in progress', $git->get_last_error() );
		$this->assertFileExists( "$this->git_dir/CHERRY_PICK_HEAD" );
		$this->assertEquals( $remote_head, $this->_rev_parse( $this->remote_repo, 'master' ) );
		$this->assertNotFalse( wp_next_scheduled( 'gitium_merge_retry' ) );

		// the other merge is over (here it was killed and left its cherry-pick)
		flock( $lock, LOCK_UN );
		fclose( $lock );
		wp_clear_scheduled_hook( 'gitium_merge_retry' );
		$this->_start_new_request();
		do_action( 'gitium_merge_retry' );

		$this->assertFileNotExists( "$this->git_dir/CHERRY_PICK_HEAD" );
		$this->assertStringEqualsFile( $this->local_file, 'local' . PHP_EOL );
		$this->assertEquals( $this->_rev_parse( $this->remote_repo, 'master' ), $this->_rev_parse( dirname( WP_CONTENT_DIR ), 'HEAD' ) );
		$this->assertFalse( wp_next_scheduled( 'gitium_merge_retry' ) );
	}

	/**
	 * The webhook (SHORTINIT, without WP-Cron) asks for the retry with an option
	 */
	function test_retry_requested_by_the_webhook_is_scheduled() {
		wp_clear_scheduled_hook( 'gitium_merge_retry' );
		update_option( 'gitium_merge_retry', time() );

		gitium_schedule_requested_merge_retry();

		$this->assertFalse( get_option( 'gitium_merge_retry' ) );
		$this->assertNotFalse( wp_next_scheduled( 'gitium_merge_retry' ) );
		wp_clear_scheduled_hook( 'gitium_merge_retry' );
	}

	// local commits on two other files, then the merge is killed after `git branch -m merge_local`,
	// the creation of master from the remote and the cherry-pick of the first commit
	private function _kill_merge_after_first_pick() {
		global $git;

		$this->_add_changes_remotely( 'remote', true );
		$first = $this->_add_untracked_changes_locally( 'first' );
		$git->add();
		$git->commit( 'Add a first file' );
		$second = $this->_add_untracked_changes_locally( 'second' );
		$git->add();
		$git->commit( 'Add a second file' );
		$git->fetch_ref();

		$this->_git( 'branch -m merge_local' );
		$this->_git( 'checkout -q -b master origin/master' );
		$this->assertEquals( 0, $this->_git( 'cherry-pick merge_local~1' ) );
		$this->_start_new_request();
		return array( $first, $second );
	}

	/**
	 * A merge killed between two cherry-picks that worked leaves no cherry-pick in progress: the commits
	 * it didn't pick were only on 'merge_local', which was kept aside, and never pushed. It's put back,
	 * with the local changes committed since then.
	 */
	function test_merge_killed_between_cherry_picks_keeps_all_commits() {
		global $git;

		list( $first, $second ) = $this->_kill_merge_after_first_pick();
		$edit = $this->_add_untracked_changes_locally( 'edit' ); // committed by the webhook before the merge

		$this->assertTrue( $this->_commit_and_merge(), 'Merge & push failed: ' . $git->get_last_error() );
		$this->assertEquals( array( 'master' ), $this->_local_branches() );
		$this->assertStringEqualsFile( $first, 'first' . PHP_EOL );
		$this->assertStringEqualsFile( $second, 'second' . PHP_EOL );
		$this->assertStringEqualsFile( $edit, 'edit' . PHP_EOL );
		$this->assertStringEqualsFile( $this->local_file, 'remote' . PHP_EOL );
		$this->assertEquals( $this->_rev_parse( $this->remote_repo, 'master' ), $this->_rev_parse( dirname( WP_CONTENT_DIR ), 'HEAD' ) );
	}

	/**
	 * When 'merge_local' can't be put back (edits in the way), the merge stops and keeps it, instead of
	 * pushing without its commits
	 */
	function test_merge_stops_when_merge_local_cannot_be_put_back() {
		global $git;

		list( , $second ) = $this->_kill_merge_after_first_pick();
		file_put_contents( $second, 'edited' . PHP_EOL ); // untracked here, in 'merge_local'
		$remote_head = $this->_rev_parse( $this->remote_repo, 'master' );
		$merge_local = $this->_rev_parse( dirname( WP_CONTENT_DIR ), 'merge_local' );

		$this->assertFalse( gitium_merge_and_push( array() ) );
		$this->assertContains( 'could not be put back', $git->get_last_error() );
		$this->assertEquals( $merge_local, $this->_rev_parse( dirname( WP_CONTENT_DIR ), 'merge_local' ) );
		$this->assertEquals( $remote_head, $this->_rev_parse( $this->remote_repo, 'master' ) );
		$this->assertStringEqualsFile( $second, 'edited' . PHP_EOL );
		unlink( $second );
	}

	/**
	 * An old 'merge_local' is kept aside, as before: replaying old commits with accept-mine could
	 * overwrite newer files of the remote
	 */
	function test_old_merge_local_is_kept_aside() {
		global $git;

		list( , $second ) = $this->_kill_merge_after_first_pick();
		touch( "$this->git_dir/refs/heads/merge_local", time() - 2 * 3600 );
		$merge_local = $this->_rev_parse( dirname( WP_CONTENT_DIR ), 'merge_local' );

		$this->assertTrue( gitium_merge_and_push( array() ), 'Merge & push failed: ' . $git->get_last_error() );
		$this->assertFileNotExists( $second );
		$branches = $this->_local_branches();
		$this->assertCount( 2, $branches );
		$backup = current( array_diff( $branches, array( 'master' ) ) );
		$this->assertStringStartsWith( 'merge_local-', $backup );
		$this->assertEquals( $merge_local, $this->_rev_parse( dirname( WP_CONTENT_DIR ), $backup ) );
	}

	/**
	 * A lock file that can't be opened (e.g. open_basedir) isn't another merge: no retry, a clear error
	 */
	function test_merge_fails_when_lock_file_cannot_be_opened() {
		global $git;

		wp_clear_scheduled_hook( 'gitium_merge_retry' );
		$lock_path = function() {
			return '/nonexistent-gitium-dir/.gitium-lock';
		};
		add_filter( 'gitium_lock_path', $lock_path );
		$merged = gitium_merge_and_push( array() );
		remove_filter( 'gitium_lock_path', $lock_path );

		$this->assertFalse( $merged );
		$this->assertContains( 'Could not open the Gitium lock file', $git->get_last_error() );
		$this->assertFalse( wp_next_scheduled( 'gitium_merge_retry' ) );
	}

	/**
	 * A killed merge is resumed from WP-Cron, without waiting for the next deploy: the first git command
	 * of the next request finds 'merge_local' and schedules the retry, which puts the commits back
	 */
	function test_killed_merge_is_resumed_from_wp_cron() {
		global $git;

		wp_clear_scheduled_hook( 'gitium_merge_retry' );
		list( $first, $second ) = $this->_kill_merge_after_first_pick();

		$git->get_local_branch(); // any request
		$this->assertNotFalse( wp_next_scheduled( 'gitium_merge_retry' ) );

		wp_clear_scheduled_hook( 'gitium_merge_retry' );
		do_action( 'gitium_merge_retry' );
		$this->assertEquals( array( 'master' ), $this->_local_branches() );
		$this->assertStringEqualsFile( $first, 'first' . PHP_EOL );
		$this->assertStringEqualsFile( $second, 'second' . PHP_EOL );
		$this->assertEquals( $this->_rev_parse( $this->remote_repo, 'master' ), $this->_rev_parse( dirname( WP_CONTENT_DIR ), 'HEAD' ) );
	}

	/**
	 * HEAD left on 'merge_local' (the production case) is fixed from WP-Cron too
	 */
	function test_head_left_on_merge_local_is_fixed_from_wp_cron() {
		global $git;

		wp_clear_scheduled_hook( 'gitium_merge_retry' );
		$this->_add_changes_remotely( 'remote', true );
		$this->_add_changes_locally( 'local', true );
		$git->fetch_ref();
		$this->_git( 'branch -m merge_local' );
		$this->_git( 'branch master origin/master' );
		$this->_start_new_request();

		$git->get_local_branch();
		$this->assertNotFalse( wp_next_scheduled( 'gitium_merge_retry' ) );

		wp_clear_scheduled_hook( 'gitium_merge_retry' );
		do_action( 'gitium_merge_retry' );
		$this->assertEquals( 'master', $git->get_local_branch() );
		$this->assertEquals( array( 'master' ), $this->_local_branches() );
		$this->assertEquals( $this->_rev_parse( $this->remote_repo, 'master' ), $this->_rev_parse( dirname( WP_CONTENT_DIR ), 'HEAD' ) );
	}

	/**
	 * 'merge_local' of a merge that is running isn't a killed merge: no retry
	 */
	function test_no_retry_while_a_merge_runs() {
		global $git;

		wp_clear_scheduled_hook( 'gitium_merge_retry' );
		$this->_git( 'branch merge_local' );
		$lock = $this->_hold_merge_lock();
		$this->_start_new_request();

		$git->get_local_branch();
		flock( $lock, LOCK_UN );
		fclose( $lock );
		$this->assertFalse( wp_next_scheduled( 'gitium_merge_retry' ) );
		$this->_git( 'branch -D merge_local' );
	}

	/**
	 * The commits of a merge interrupted too long ago are kept aside and shown in an admin notice until
	 * the branch is deleted
	 */
	function test_kept_commits_are_shown_until_the_branch_is_deleted() {
		global $git;

		delete_option( 'gitium_kept_merge_commits' );
		$this->_kill_merge_after_first_pick();
		touch( "$this->git_dir/refs/heads/merge_local", time() - 2 * 3600 );
		$this->assertTrue( gitium_merge_and_push( array() ), 'Merge & push failed: ' . $git->get_last_error() );

		$kept = gitium_kept_merge_commits();
		$this->assertCount( 1, $kept );
		$backup = key( $kept );
		$this->assertStringStartsWith( 'merge_local-', $backup );
		$this->assertEquals( 1, $kept[ $backup ] ); // the second commit, the first one was picked

		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		gitium_kept_merge_commits_notice();
		$notice = ob_get_clean();
		$this->assertContains( esc_html( $backup ), $notice );
		$this->assertContains( 'Add a second file', $notice );
		$this->assertContains( 'Merge and push these commits', $notice );
		$this->assertNotContains( 'Discard', $notice );

		// deleted by hand: the notice goes away
		$this->_git( 'branch -D ' . escapeshellarg( $backup ) );
		$this->assertEmpty( gitium_kept_merge_commits() );
		$this->assertFalse( get_option( 'gitium_kept_merge_commits' ) );
		ob_start();
		gitium_kept_merge_commits_notice();
		$this->assertEmpty( ob_get_clean() );
	}

	// a merge killed after its first cherry-pick more than an hour ago: its second commit, which changes
	// the file also changed on the remote, is kept aside by the next merge. Returns the kept branch.
	private function _keep_commits_of_old_killed_merge() {
		global $git;

		$this->_add_changes_remotely( 'remote', true );
		$this->_add_untracked_changes_locally( 'first' );
		$git->add();
		$git->commit( 'Add a first file' );
		$this->_add_changes_locally( 'local', true );
		$git->fetch_ref();
		$this->_git( 'branch -m merge_local' );
		$this->_git( 'checkout -q -b master origin/master' );
		$this->assertEquals( 0, $this->_git( 'cherry-pick merge_local~1' ) );
		touch( "$this->git_dir/refs/heads/merge_local", time() - 2 * 3600 );
		$this->_start_new_request();

		$this->assertTrue( gitium_merge_and_push( array() ), 'Merge & push failed: ' . $git->get_last_error() );
		$this->assertStringEqualsFile( $this->local_file, 'remote' . PHP_EOL );
		$kept = gitium_kept_merge_commits();
		$this->assertCount( 1, $kept );
		return key( $kept );
	}

	// runs the handler of the notice's buttons; the redirect is turned into an exception instead of exit
	private function _press_kept_commits_button( $branch ) {
		$nonce                = wp_create_nonce( 'gitium_kept_merge_commits' );
		$_REQUEST['_wpnonce'] = $nonce;
		$_POST                = array( '_wpnonce' => $nonce, 'branch' => $branch );
		$throw                = function () {
			throw new Exception( 'redirected' );
		};
		$die_handler = function () {
			return function ( $message ) {
				throw new WPDieException( is_string( $message ) ? $message : 'wp_die' );
			};
		};
		add_filter( 'wp_redirect', $throw );
		add_filter( 'wp_die_handler', $die_handler, 99 );
		try {
			gitium_kept_merge_commits_action();
		} catch ( WPDieException $e ) {
			throw $e;
		} catch ( Exception $e ) {
			$this->assertEquals( 'redirected', $e->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $throw );
			remove_filter( 'wp_die_handler', $die_handler, 99 );
			unset( $_REQUEST['_wpnonce'] );
			$_POST = array();
		}
		return get_transient( 'gitium_kept_merge_result_' . get_current_user_id() );
	}

	/**
	 * "Merge and push these commits": the kept commits are merged with accept-mine and pushed, the
	 * notice warned about the file of the remote they replace, the branch is deleted
	 */
	function test_kept_commits_are_merged_with_the_button() {
		global $git;

		$backup = $this->_keep_commits_of_old_killed_merge();
		// one more change on the remote, to a file the kept commits don't change: it's kept too
		exec( "cd {$this->work_repo} ; git pull -q ; echo 'remote only' > remote-only.txt ; git add remote-only.txt ; git commit -q -m 'Remote only' ; git push -q" );
		$git->fetch_ref();
		$this->assertEquals( array( $this->work_fname ), $git->get_files_changed_on_both( $backup ) );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );
		ob_start();
		gitium_kept_merge_commits_notice();
		$this->assertContains( '<code>' . $this->work_fname . '</code>', ob_get_clean() );

		list( $success, $message ) = $this->_press_kept_commits_button( $backup );

		$this->assertTrue( $success, $message );
		$this->assertStringEqualsFile( $this->local_file, 'local' . PHP_EOL ); // the local version wins
		$this->assertStringEqualsFile( dirname( WP_CONTENT_DIR ) . '/remote-only.txt', 'remote only' . PHP_EOL );
		$this->delete_on_teardown[] = dirname( WP_CONTENT_DIR ) . '/remote-only.txt';
		$this->assertEquals( array( 'master' ), $this->_local_branches() );
		$this->assertEquals( $this->_rev_parse( $this->remote_repo, 'master' ), $this->_rev_parse( dirname( WP_CONTENT_DIR ), 'HEAD' ) );
		$this->assertEmpty( gitium_kept_merge_commits() );
	}

	// only a branch recorded as kept can be merged from the form
	function test_kept_commits_button_refuses_other_branches() {
		$backup      = $this->_keep_commits_of_old_killed_merge();
		$remote_head = $this->_rev_parse( $this->remote_repo, 'master' );
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'administrator' ) ) );

		list( $success, $message ) = $this->_press_kept_commits_button( 'master' );

		$this->assertFalse( $success );
		$this->assertContains( 'There are no kept commits', $message );
		$this->assertEquals( $remote_head, $this->_rev_parse( $this->remote_repo, 'master' ) );
		$this->assertContains( $backup, $this->_local_branches() );
	}

	// a kept branch whose changes all got on the local branch (e.g. by hand) is deleted, nothing is lost
	function test_kept_branch_already_merged_is_deleted() {
		$backup = $this->_keep_commits_of_old_killed_merge();
		$this->assertEquals( 0, $this->_git( 'branch -f ' . escapeshellarg( $backup ) . ' HEAD' ) );

		$this->assertEmpty( gitium_kept_merge_commits() );
		$this->assertEquals( array( 'master' ), $this->_local_branches() );
	}

	/**
	 * @expectedException WPDieException
	 */
	function test_kept_commits_button_needs_the_capability() {
		$backup = $this->_keep_commits_of_old_killed_merge();
		wp_set_current_user( $this->factory->user->create( array( 'role' => 'editor' ) ) );

		$this->_press_kept_commits_button( $backup );
	}
}

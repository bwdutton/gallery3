<?php defined('SYSPATH') OR die('No direct access allowed.');
/**
 * Session redis driver.
 *
 * @package    Kohana
 * @author     Kohana Team
 * @copyright  (c) 2007-2009 Kohana Team
 * @license    http://kohanaphp.com/license
 */
class Session_Redis_Driver implements Session_Driver {

	// Configuration
	protected $config;

	// Redis backend
	protected $backend;

	// Encryption
	protected $encrypt;

	// Key prefix
	protected $prefix = '';

	public function __construct()
	{
		// Load configuration
		$this->config = Kohana::config('session');

		if ( ! empty($this->config['encryption']))
		{
			// Load encryption
			$this->encrypt = Encrypt::instance();
		}

		if ( ! extension_loaded('redis'))
			throw new Kohana_Exception('The redis PHP extension must be loaded to use this driver.');

		if (empty($this->config['server']) || ! is_array($this->config['server']))
			throw new Kohana_Exception('Define the "server" settings in your session config');

		if (empty($this->config['server']['host']))
			throw new Kohana_Exception('Missing Redis host');

		if (isset($this->config['server']['prefix']))
		{
			$this->prefix = (string) $this->config['server']['prefix'];
		}

		$this->backend = new Redis;
		$this->connect();

		Kohana_Log::add('debug', 'Session Redis Driver Initialized');
	}

	protected function connect()
	{
		$server = $this->config['server'];
		$method = ! empty($server['persistent']) ? 'pconnect' : 'connect';

		if ( ! empty($server['port']))
		{
			$connected = isset($server['timeout'])
				? $this->backend->$method($server['host'], (int) $server['port'], (float) $server['timeout'])
				: $this->backend->$method($server['host'], (int) $server['port']);
		}
		elseif (isset($server['timeout']))
		{
			$is_socket = str_starts_with($server['host'], '/') || str_starts_with($server['host'], 'unix://');
			$default_port = $is_socket ? -1 : 6379;
			$connected = $this->backend->$method($server['host'], $default_port, (float) $server['timeout']);
		}
		else
		{
			$connected = $this->backend->$method($server['host']);
		}

		if ( ! $connected)
		{
			throw new Kohana_Exception('Unable to connect to Redis server at :host:', [':host:' => $server['host']]);
		}

		$auth = $server['auth'] ?? ($server['password'] ?? NULL);
		if ($auth !== NULL && $auth !== FALSE && $auth !== '' && $auth !== [])
		{
			if ( ! $this->backend->auth($auth))
			{
				throw new Kohana_Exception('Redis authentication failed');
			}
		}

		if (isset($server['database']))
		{
			if ( ! $this->backend->select((int) $server['database']))
			{
				throw new Kohana_Exception('Unable to select Redis database :db:', [':db:' => (int) $server['database']]);
			}
		}
	}

	public function open($path, $name)
	{
		if ( ! $this->backend->isConnected())
		{
			$this->connect();
		}

		return TRUE;
	}

	public function close()
	{
		if (empty($this->config['server']['persistent']) && $this->backend->isConnected())
		{
			$this->backend->close();
		}

		return TRUE;
	}

	public function read($id)
	{
		$data = $this->backend->get($this->prefix . $id);

		if ( ! is_string($data) || $data === '')
		{
			return '';
		}

		$decoded = ($this->encrypt === NULL) ? base64_decode($data, TRUE) : $this->encrypt->decode($data);

		return is_string($decoded) ? $decoded : '';
	}

	public function write($id, $data)
	{
		if ( ! Session::$should_save)
			return TRUE;

		$ttl = (int) ini_get('session.gc_maxlifetime');
		if ($ttl <= 0)
		{
			$ttl = empty($this->config['expiration']) ? 86400 : (int) $this->config['expiration'];
		}

		return (bool) $this->backend->setEx(
			$this->prefix . $id,
			$ttl,
			($this->encrypt === NULL) ? base64_encode($data) : $this->encrypt->encode($data)
		);
	}

	public function destroy($id)
	{
		$this->backend->del($this->prefix . $id);

		return TRUE;
	}

	public function regenerate()
	{
		// Generate a new session id and delete the old session
		session_regenerate_id(TRUE);

		// Return new session id
		return session_id();
	}

	public function gc($maxlifetime)
	{
		// Redis handles expiration automatically via TTL
		return TRUE;
	}

} // End Session Redis Driver

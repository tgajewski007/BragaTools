<?php

namespace braga\tools\api;

use braga\graylogger\BaseLogger;
use braga\tools\api\types\response\ErrorResponseType;
use braga\tools\exception\BragaException;
use braga\tools\exception\BusinesException;
use braga\tools\tools\JsonSerializer;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\BadResponseException;
use Monolog\Level;
use Psr\Http\Message\ResponseInterface;
/**
 * Created 04.02.2024 13:13
 * error prefix BR:202
 * @autor Tomasz Gajewski
 */
abstract class RestClient
{
	// -----------------------------------------------------------------------------------------------------------------
	const MAX_LOGGED_BODY_SIZE = 2048;
	// -----------------------------------------------------------------------------------------------------------------
	protected Client $client;
	protected ?ResponseInterface $response = null;
	// -----------------------------------------------------------------------------------------------------------------
	/**
	 * @param string $baseUrl
	 * @param BaseLogger $loggerClassNama
	 */
	public function __construct(protected string $baseUrl, protected string $loggerClassNama = BaseLogger::class)
	{
		$this->client = new Client();
	}
	// -----------------------------------------------------------------------------------------------------------------
	abstract protected function getHeaders();
	// -----------------------------------------------------------------------------------------------------------------
	/**
	 * @param string $url
	 * @param mixed $body
	 * @return ResponseInterface
	 */
	protected function post($url, $body)
	{
		$options = array();
		$options["headers"] = $this->getHeaders();
		if(!is_null($body))
		{
			$options["body"] = JsonSerializer::toJson($body);
			$this->logRequest($this->baseUrl . $url, $options["body"]);
		}
		try
		{
			$this->response = $this->client->post($this->baseUrl . $url, $options);
			$this->logResponse($this->baseUrl . $url, $this->response);
		}
		catch(BadResponseException $e)
		{
			$this->response = $e->getResponse();
			$this->logResponse($this->baseUrl . $url, $this->response, Level::Error);
		}
		return $this->response;
	}
	// -----------------------------------------------------------------------------------------------------------------
	/**
	 * @param string $url
	 * @param mixed $body
	 * @return ResponseInterface
	 */
	protected function put($url, $body)
	{
		$options = array();
		$options["headers"] = $this->getHeaders();
		if(!is_null($body))
		{
			$options["body"] = JsonSerializer::toJson($body);
			$this->logRequest($this->baseUrl . $url, $options["body"]);
		}
		try
		{
			$this->response = $this->client->put($this->baseUrl . $url, $options);
			$this->logResponse($this->baseUrl . $url, $this->response);
		}
		catch(BadResponseException $e)
		{
			$this->response = $e->getResponse();
			$this->logResponse($this->baseUrl . $url, $this->response, Level::Error);
		}
		return $this->response;
	}
	// -----------------------------------------------------------------------------------------------------------------
	/**
	 * @param string $url
	 * @return ResponseInterface
	 */
	protected function get($url)
	{
		$options = array();
		$options["headers"] = $this->getHeaders();
		$this->logRequest($this->baseUrl . $url, null);
		try
		{
			$this->response = $this->client->get($this->baseUrl . $url, $options);
			$this->logResponse($this->baseUrl . $url, $this->response);
		}
		catch(BadResponseException $e)
		{
			$this->response = $e->getResponse();
			$this->logResponse($this->baseUrl . $url, $this->response, Level::Error);
		}
		return $this->response;
	}
	// -----------------------------------------------------------------------------------------------------------------
	/**
	 * @param string $url
	 * @return ResponseInterface
	 */
	protected function delete($url)
	{
		$options = array();
		$options["headers"] = $this->getHeaders();
		$this->logRequest($this->baseUrl . $url, null);
		try
		{
			$this->response = $this->client->delete($this->baseUrl . $url, $options);
			$this->logResponse($this->baseUrl . $url, $this->response);
		}
		catch(BadResponseException $e)
		{
			$this->response = $e->getResponse();
			$this->logResponse($this->baseUrl . $url, $this->response, Level::Error);
		}
		return $this->response;
	}
	// -----------------------------------------------------------------------------------------------------------------
	protected function logRequest($url, $body)
	{
		$context = array();
		if(mb_strlen($body ?? "") < self::MAX_LOGGED_BODY_SIZE)
		{
			$context["body"] = $body;
		}
		else
		{
			$context["body"] = mb_substr($body ?? "", 0, self::MAX_LOGGED_BODY_SIZE) . "...";
		}
		$context["class"] = static::class;
		$this->loggerClassNama::info($url, $context);
	}
	// -----------------------------------------------------------------------------------------------------------------
	protected function logResponse($url, ResponseInterface $res, $level = Level::Info)
	{
		$context = array();
		$body = $res->getBody()->getContents();
		if(mb_strlen($body ?? "") < self::MAX_LOGGED_BODY_SIZE)
		{
			$context["body"] = $body;
		}
		else
		{
			$context["body"] = mb_substr($body ?? "", 0, self::MAX_LOGGED_BODY_SIZE) . "...";
		}
		$context["class"] = static::class;
		$context["status"] = strval($res->getStatusCode());
		$this->loggerClassNama::log($level, $url . " Response: " . $res->getStatusCode(), $context);
		$res->getBody()->rewind();
	}
	// -----------------------------------------------------------------------------------------------------------------
	/**
	 * @template T
	 * @param ResponseInterface $res
	 * @param class-string<T> $class
	 * @param number $successCode
	 * @return T
	 * @throws BragaException
	 */
	protected function inteprete(ResponseInterface $res, $class, $successCode = 200)
	{
		$json = $res->getBody()->getContents();
		if(empty($json) && !empty($class))
		{
			throw new BragaException("BR:20201 Pusta odpowiedż: " . $res->getStatusCode() . " " . $res->getReasonPhrase(), 20201);
		}
		if($res->getStatusCode() == $successCode)
		{
			if(empty($class))
			{
				return null;
			}
			else
			{
				return JsonSerializer::fromJson($json, $class);
			}
		}
		else
		{
			$this->throwBusinesException($json, $res->getStatusCode(), $res->getReasonPhrase());
		}
	}
	// -----------------------------------------------------------------------------------------------------------------
	/**
	 * @template T
	 * @param ResponseInterface $res
	 * @param class-string<T> $class
	 * @param number $successCode
	 * @return T[]
	 * @throws BusinesException
	 */
	protected function intepreteArray(ResponseInterface $res, $class, $successCode = 200)
	{
		$json = $res->getBody()->getContents();
		if(empty($json) && !empty($class))
		{
			throw new BusinesException("BR:20202 Pusta odpowiedż: " . $res->getStatusCode() . " " . $res->getReasonPhrase(), 20202);
		}
		if($res->getStatusCode() == $successCode)
		{
			return JsonSerializer::arrayFromJson($json, $class);
		}
		else
		{
			$this->throwBusinesException($json, $res->getStatusCode(), $res->getReasonPhrase());
		}
	}
	// -----------------------------------------------------------------------------------------------------------------
	protected function intepreteBin(ResponseInterface $res, $successCode = 200)
	{
		$json = $res->getBody()->getContents();
		if(empty($json))
		{
			throw new BusinesException("BR:20203 Pusta odpowiedż: " . $res->getStatusCode() . " " . $res->getReasonPhrase(), 20203);
		}
		if($res->getStatusCode() == $successCode)
		{
			return $json;
		}
		else
		{
			$this->throwBusinesException($json, $res->getStatusCode(), $res->getReasonPhrase());
		}
	}
	// -----------------------------------------------------------------------------------------------------------------
	protected function throwBusinesException(string $responseContent, int $code, string $message)
	{
		$resError = JsonSerializer::fromJson($responseContent, ErrorResponseType::class);
		if(count($resError->error) > 0)
		{
			$err = reset($resError->error);
			throw new BusinesException("BR:20204 " . $err->number . " " . $err->description, 20204);
		}
		else
		{
			throw new BragaException("BR:20205 Błąd HTTP: {$code} {$message}", 20205);
		}
	}
	// -----------------------------------------------------------------------------------------------------------------

}

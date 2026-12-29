<?php
namespace braga\tools\tools;
use braga\tools\exception\UploadMangerException;
use Exception;

/**
 * Created on 25.12.2016 14:26:14
 * error prefix
 * @author Tomasz Gajewski
 * @package
 *
 */
class UploadFileManagerAjax extends UploadFileManager
{
	// -------------------------------------------------------------------------
	private $inputFromPost;
	// -------------------------------------------------------------------------
	/**
	 * @param string $postName
	 * @return UploadFileManager
	 * @throws Exception
	 */
	public static function getFileContent($postName)
	{
		$retval = new self();
		$retval->setInputFromPost(PostChecker::get($postName));
		if(mb_strlen($retval->getInputFromPost()) < 8)
		{
			throw new UploadMangerException("BR:21001 File not transmited", 21001);
		}
		$retval->decodeAndSetContent();
		$retval->decodeAndSetMime();
		$retval->setSize(strlen($retval->getContent()));
		$retval->setOrginalFilename(PostChecker::get($postName . "_file_name"));
		$retval->clearMem();
		return $retval;
	}
	// -------------------------------------------------------------------------
	private function decodeAndSetContent()
	{
		$startPos = strpos($this->getInputFromPost(), ';base64,');
		if(false === $startPos)
		{
			throw new \braga\tools\exception\BragaException("BR:21002 Transmision error, see log", 21002);
		}
		$startPos += +strlen(';base64,');
		$contentBase64 = substr($this->getInputFromPost(), $startPos);
		$content = base64_decode($contentBase64);
		if(false === $content)
		{
			throw new \braga\tools\exception\BragaException("BR:21003 Transmision error: error decode content from base64", 21003);
		}
		$this->setContent($content);
	}
	// -------------------------------------------------------------------------
	private function decodeAndSetMime()
	{
		$startPos = strpos($this->getInputFromPost(), 'data:');
		$endPos = strpos($this->getInputFromPost(), ';base64,');
		if($startPos === false || $endPos === false)
		{
			return;
		}
		$startPos += strlen('data:');
		$mime = substr($this->getInputFromPost(), $startPos, $endPos - $startPos);
		$this->setMimeType($mime);
	}
	// -------------------------------------------------------------------------
	private function getInputFromPost()
	{
		return $this->inputFromPost;
	}
	// -------------------------------------------------------------------------
	private function setInputFromPost($inputFromPost)
	{
		$this->inputFromPost = $inputFromPost;
	}
	// -------------------------------------------------------------------------
	private function clearMem()
	{
		unset($this->inputFromPost);
	}
	// -------------------------------------------------------------------------
}
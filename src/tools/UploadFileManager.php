<?php
namespace braga\tools\tools;
use braga\tools\exception\UploadMangerException;
use Exception;
use SplFileInfo;

/**
 * Created on 25.12.2016 14:26:14
 * error prefix
 * @author Tomasz Gajewski
 * @package
 *
 */
class UploadFileManager
{
	// -------------------------------------------------------------------------
	protected $size;
	protected $mimeType;
	protected $temporaryFilename;
	protected $orginalFilename;
	protected $content;
	// -------------------------------------------------------------------------
	/**
	 * @param string $postName
	 * @return UploadFileManager
	 * @throws Exception
	 */
	public static function getFileContent($postName)
	{
		$retval = new self();
		if(isset($_FILES[$postName]))
		{
			if($_FILES[$postName]["error"] == UPLOAD_ERR_OK)
			{
				$tempFileName = $_FILES[$postName]["tmp_name"];
				$retval->setTemporaryFilename($tempFileName);
				if(is_uploaded_file($tempFileName))
				{
					$retval->setSize($_FILES[$postName]["size"]);
					$retval->setOrginalFilename($_FILES[$postName]["name"]);
					$retval->setMimeType($_FILES[$postName]["type"]);
					$retval->setContent(file_get_contents($tempFileName));
					return $retval;
				}
				else
				{
					throw new UploadMangerException("BR:20901 File not uploaded", 20901);
				}
			}
			else
			{
				throw new UploadMangerException("BR:20902 Transmision error: " . $_FILES[$postName]["error"], 20902);
			}
		}
		else
		{
			throw new UploadMangerException("BR:20903 File not transmited", 20903);
		}
	}
	// -------------------------------------------------------------------------
	public function getSize()
	{
		return $this->size;
	}
	// -------------------------------------------------------------------------
	public function setSize($size)
	{
		$this->size = $size;
	}
	// -------------------------------------------------------------------------
	public function getMimeType()
	{
		return $this->mimeType;
	}
	// -------------------------------------------------------------------------
	public function setMimeType($mimeType)
	{
		$this->mimeType = $mimeType;
	}
	// -------------------------------------------------------------------------
	public function getTemporaryFilename()
	{
		return $this->temporaryFilename;
	}
	// -------------------------------------------------------------------------
	public function setTemporaryFilename($temporaryFilename)
	{
		$this->temporaryFilename = $temporaryFilename;
	}
	// -------------------------------------------------------------------------
	public function getOrginalFilename()
	{
		return $this->orginalFilename;
	}
	// -------------------------------------------------------------------------
	public function getOrginalFilenameFlated()
	{
		$file = new SplFileInfo($this->orginalFilename);
		$retval = plCharset($file->getBasename('.' . $file->getExtension()));
		$retval .= ".";
		$retval .= plCharset($file->getExtension());
		return $retval;
	}
	// -------------------------------------------------------------------------
	public function setOrginalFilename($orginalFilename)
	{
		$this->orginalFilename = $orginalFilename;
	}
	// -------------------------------------------------------------------------
	public function getContent()
	{
		return $this->content;
	}
	// -------------------------------------------------------------------------
	public function setContent($content)
	{
		$this->content = $content;
	}
	// -------------------------------------------------------------------------
}
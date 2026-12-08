<?php

dol_include_once('/huschfilemanagement/class/api_huschfilemanagement.class.php');

/**
 * Document folder of a manufacturing order, with the location and rules of the huschfilemanagement upload.
 */
class MoCorrectionFileStore extends HuschFileManagement
{
	public function remove(int $orderId, string $path): bool
	{
		$context = $this->getObjectContext('mrp', $orderId, true);
		return $context !== null && $context['client']->delete($context['basePath'].'/'.$path);
	}
}

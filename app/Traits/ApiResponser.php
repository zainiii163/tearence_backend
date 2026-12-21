<?php

namespace App\Traits;

trait ApiResponser{

    protected function successResponse($data, $message = null, $code = 200)
	{
		return response()->json([
			'status' => 'Success', 
			'message' => $message, 
			'data' => $data
		], $code);
	}

	protected function errorResponse($message = null, $code = 400)
	{
		$response = response()->json([
			'status' => 'Error',
			'message' => $message,
			'data' => null,
			'correlation_id' => request()->attributes->get('correlation_id'),
		], $code);

		if ($correlationId = request()->attributes->get('correlation_id')) {
			$response->headers->set('X-Correlation-ID', $correlationId);
		}

		return $response;
	}

}

<?php

namespace App\Http\Requests;

use App\Helpers\Qs;
use Illuminate\Foundation\Http\FormRequest;

class UserRequest extends FormRequest
{

    public function authorize()
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array
     */
    public function rules()
    {
        $store =  [
            'name' => 'required|string|min:6|max:150',
            'password' => 'nullable|string|min:3|max:50',
            'user_type' => 'required',
            'gender' => 'required|string',
            'phone' => 'sometimes|nullable|string|min:6|max:20',
            'email' => 'sometimes|nullable|email|max:100|unique:users',
            'username' => ['sometimes', 'nullable', 'regex:/^[A-Za-z0-9._-]+$/', 'min:4', 'max:100', 'unique:users'],
            'photo' => 'sometimes|nullable|image|mimes:jpeg,gif,png,jpg|max:2048',
            'address' => 'required|string|min:6|max:120',
            'state_id' => 'required',
            'lga_id' => 'nullable',   // LGA is hidden on the forms for now (SHOW_LGA)
            'nal_id' => 'required',
            'employment_type' => 'sometimes|nullable|in:full_time,part_time',
            'job_title' => 'sometimes|nullable|string|max:60',
            'dob' => 'sometimes|nullable|date|before:today',
            'clock_id' => 'sometimes|nullable|alpha_num|max:30',
        ];
        $update =  [
            'name' => 'required|string|min:6|max:150',
            'gender' => 'required|string',
            'phone' => 'sometimes|nullable|string|min:6|max:20',
            'phone2' => 'sometimes|nullable|string|min:6|max:20',
            'email' => 'sometimes|nullable|email|max:100|unique:users,email,'.$this->user,
            'father_phone' => 'sometimes|nullable|string|min:6|max:20',
            'mother_phone' => 'sometimes|nullable|string|min:6|max:20',
            'guardian_phone' => 'sometimes|nullable|string|min:6|max:20',
            'father_email' => 'sometimes|nullable|email|max:100',
            'mother_email' => 'sometimes|nullable|email|max:100',
            'photo' => 'sometimes|nullable|image|mimes:jpeg,gif,png,jpg|max:2048',
            'address' => 'required|string|min:6|max:120',
            'state_id' => 'required',
            'lga_id' => 'nullable',   // LGA is hidden on the forms for now (SHOW_LGA)
            'nal_id' => 'required',
            'employment_type' => 'sometimes|nullable|in:full_time,part_time',
            'job_title' => 'sometimes|nullable|string|max:60',
            'dob' => 'sometimes|nullable|date|before:today',
            'clock_id' => 'sometimes|nullable|alpha_num|max:30',
        ];
        return ($this->method() === 'POST') ? $store : $update;
    }

    public function attributes()
    {
        return  [
            'nal_id' => 'Nationality',
            'state_id' => 'State',
            'lga_id' => 'LGA',
            'user_type' => 'User',
            'phone2' => 'Telephone',
        ];
    }

    protected function getValidatorInstance()
    {
        if($this->method() === 'POST'){
            $input = $this->all();

            $input['user_type'] = Qs::decodeHash($input['user_type']);

            $this->getInputSource()->replace($input);

        }

        if($this->method() === 'PUT'){
            $this->user = Qs::decodeHash($this->user);
        }

        return parent::getValidatorInstance();

    }

    /** A nationality, state or LGA typed in (not in the list) is added before saving. */
    protected function passedValidation()
    {
        \App\Support\Locations::resolve($this);
    }
}

run "plan_with_restricted_ssh" {
  command = plan

  variables {
    ami_id           = "ami-0b31b62e84f68cacd"
    allowed_ssh_cidr = "203.0.113.10/32"
  }

  assert {
    condition     = aws_instance.churchcrm.metadata_options[0].http_tokens == "required"
    error_message = "IMDSv2 must be required"
  }

  assert {
    condition     = aws_instance.churchcrm.root_block_device[0].encrypted == true
    error_message = "Root block device must be encrypted"
  }

  assert {
    condition     = aws_ebs_volume.churchcrm_data.encrypted == true
    error_message = "Data EBS volume must be encrypted"
  }
}
